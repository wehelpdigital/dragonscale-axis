<?php

namespace App\Services\Dashboard;

use App\Support\RgDb;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Throwable;

/**
 * Dashboard > Reports (2026-12-15, the user: "add a reports tab to the dashboard too"): every
 * business at a glance, for one admin and a range (7 / 30 / 90 days / all, Philippine days).
 *
 * Where each number comes from (one source per number, so a tile is the sum of its chart):
 *  - money in is in pesos and counted once:
 *      E-commerce  ecom_orders (deleteStatus 1, orderStatus complete / refunded, grandTotal, by created_at),
 *                  minus the orders the ventures log there: SAL- (Games), STR- (Streamr), MLY- (Meetly,
 *                  counted from its own payments instead) and ANI- (anee.io's old checkout);
 *      Games       ecom_orders SAL- (the game orders, already in pesos at the saved rate);
 *      Streamr     ecom_orders STR-;
 *      Meetly      meetly_payments status paid, amount, by paidAt (PHP);
 *      anee.io     as_orders status approved, total, by approvedAt (PHP only; USD orders are left out
 *                  and said so: no peso value is stored for them), plus the old ANI- e-commerce orders;
 *      TouristGuidePh  rg_gp_topups approved (php_amount, by reviewed_at);
 *    refunds (ecom_refund_requests processed, by processedAt) are not taken off "money in"; the
 *    store's own "Net sales" tile takes its refunds off;
 *  - sign-ups: anee.io members (anisystem_users, not pending), TouristGuidePh accounts (rg_owners),
 *    Games players (registeredAt), Streamr clients and Meetly clients (registeredAt);
 *  - waiting for you (now, not in a range): anee.io orders in review, new TouristGuidePh inquiries and
 *    pending top-ups, Games payments in review, Streamr / store payments to check, Meetly payments in review;
 *  - LinkedIn, Studio and Lead Finder are the signed-in admin's own numbers (usersId); Studio's
 *    followers are the companies' pages, shared by every admin; everything else is business-wide.
 * The Resort Guru site writes UTC times, so its rows are moved to Philippine days (+8 h); the rest
 * of the tables hold Philippine wall-clock times. Each business is built on its own: a missing table
 * or a failing query turns only that section into "Could not load this part" (and a log line).
 * "All" starts at the first record (capped at MAX_DAYS); past WEEKLY_AFTER days, days are summed
 * into weeks (Monday first). The result is cached per admin and range for CACHE_SECONDS.
 */
final class DashboardReports
{
    public const RANGES = ['7' => 7, '30' => 30, '90' => 90, 'all' => null];

    public const DEFAULT_RANGE = '30';

    public const MAX_DAYS = 730;

    public const WEEKLY_AFTER = 90;

    public const TZ = 'Asia/Manila';

    public const CACHE_SECONDS = 300;

    /** The sidebar order: the order of the sections. */
    public const ORDER = ['anee', 'tgph', 'games', 'streamr', 'meetly', 'linkedin', 'studio', 'leadfinder', 'store'];

    /**
     * The businesses that take money, in sidebar order. They are the only ones that share a chart,
     * so this is the colour order (eight colours cover them; the other three never share a chart).
     */
    public const MONEY = ['anee', 'tgph', 'games', 'streamr', 'meetly', 'store'];

    public const NAMES = [
        'anee' => 'anee.io', 'tgph' => 'TouristGuidePh', 'games' => 'Games', 'streamr' => 'Streamr', 'meetly' => 'Meetly',
        'linkedin' => 'LinkedIn', 'studio' => 'Studio', 'leadfinder' => 'Lead Finder', 'store' => 'E-commerce',
    ];

    /** Accounts anee.io makes for itself (its AI technician), not people. */
    private const ANEE_SYSTEM_EMAILS = ['ai-technician@anisenso.system', 'technician@anee.io'];

    private Carbon $now;

    private Carbon $start;

    private Carbon $end;

    /** The period before, of the same length (null for "All"). */
    private ?Carbon $prevStart = null;

    private ?Carbon $prevEnd = null;

    private string $range;

    private int $days;

    private string $unit = 'day';

    /** bucket key (Y-m-d; a week is its Monday) => label, in order */
    private array $buckets = [];

    /** main-connection tables that exist (lowercase name => true) */
    private ?array $tables = null;

    private ?array $rgTables = null;

    private ?array $ecom = null;

    public function __construct(private int $userId, ?Carbon $now = null)
    {
        $this->now = ($now ?? Carbon::now(self::TZ))->copy()->setTimezone(self::TZ);
    }

    /** The report, from the cache when it is younger than CACHE_SECONDS (unless $fresh). */
    public static function cached(int $userId, string $range, bool $fresh = false): array
    {
        $key = 'dashboard-reports:v1:' . $userId . ':' . $range;
        if (! $fresh) {
            try {
                $hit = Cache::get($key);
                if (is_array($hit)) {
                    $hit['updated']['cached'] = true;

                    return $hit;
                }
            } catch (Throwable $e) {
                // a broken cache store only costs the speed-up
            }
        }
        $data = (new self($userId))->build($range);
        try {
            Cache::put($key, $data, self::CACHE_SECONDS);
        } catch (Throwable $e) {
            // ditto
        }

        return $data;
    }

    public function build(?string $range): array
    {
        $this->range = array_key_exists((string) $range, self::RANGES) ? (string) $range : self::DEFAULT_RANGE;
        $this->period();

        $sections = [];
        $agg = [];
        foreach (self::ORDER as $key) {
            try {
                $s = $this->{$key}();
                $agg[$key] = array_intersect_key($s, array_flip(['money', 'paid', 'signups', 'waiting', 'refunds', 'moneyNote']));
                $sections[] = $this->section($key) + array_diff_key($s, $agg[$key]) + ['ok' => true];
            } catch (Throwable $e) {
                Log::error('Dashboard reports: ' . self::NAMES[$key] . ' could not be loaded: ' . $e->getMessage(), ['exception' => $e]);
                $sections[] = $this->section($key) + ['ok' => false];
            }
        }

        return [
            'range' => [
                'key' => $this->range, 'unit' => $this->unit, 'days' => $this->days,
                'from' => $this->start->format('Y-m-d'), 'to' => $this->end->format('Y-m-d'),
                'label' => $this->start->format('M j, Y') . ' to ' . $this->end->format('M j, Y'),
                'before' => $this->prevStart ? $this->before() : null,
            ],
            'labels' => array_values($this->buckets),
            'keys' => array_keys($this->buckets),
            'order' => self::ORDER,
            'colorOrder' => self::MONEY,
            'names' => self::NAMES,
            'kpis' => $this->kpis($agg),
            'money' => $this->moneyBlock($agg),
            'sections' => $sections,
            'updated' => ['at' => $this->now->format(DATE_ATOM), 'label' => $this->now->format('M j, g:i A'), 'cached' => false],
        ];
    }

    // ==================== range ====================

    private function period(): void
    {
        $this->end = $this->now->copy()->endOfDay();
        $days = self::RANGES[$this->range];
        if ($days === null) {
            $first = $this->firstDay();
            $days = $first ? (int) $first->diffInDays($this->end->copy()->startOfDay()) + 1 : (int) self::DEFAULT_RANGE;
        }
        $this->days = max(1, min(self::MAX_DAYS, $days));
        $this->start = $this->end->copy()->subDays($this->days - 1)->startOfDay();
        if (self::RANGES[$this->range] !== null) {
            $this->prevEnd = $this->start->copy()->subSecond();
            $this->prevStart = $this->start->copy()->subDays($this->days);
        }
        $this->unit = $this->days > self::WEEKLY_AFTER ? 'week' : 'day';
        foreach (CarbonPeriod::create($this->start->copy(), '1 day', $this->end->copy()->startOfDay()) as $day) {
            $key = $this->bucket(Carbon::instance($day)->format('Y-m-d'));
            $this->buckets[$key] ??= Carbon::parse($key, self::TZ)->format('M j');   // a week shows as its Monday
        }
    }

    /** The first day anything was recorded (for "All"), at most MAX_DAYS back. */
    private function firstDay(): ?Carbon
    {
        $cap = $this->end->copy()->subDays(self::MAX_DAYS - 1)->startOfDay();
        $uid = $this->userId;
        // no lower bound: a first record older than the cap makes the range the cap
        $parts = [
            'ecom_orders' => ["SELECT MIN(created_at) AS d FROM ecom_orders WHERE deleteStatus = 1 AND orderStatus IN ('complete', 'refunded')", []],
            'as_orders' => ["SELECT MIN(approvedAt) AS d FROM as_orders WHERE status = 'approved'", []],
            'anisystem_users' => ['SELECT MIN(created_at) AS d FROM anisystem_users WHERE deleteStatus = 1', []],
            'games_players' => ["SELECT MIN(registeredAt) AS d FROM games_players WHERE delete_status = 'active'", []],
            'streamr_clients' => ["SELECT MIN(registeredAt) AS d FROM streamr_clients WHERE delete_status = 'active'", []],
            'meetly_payments' => ["SELECT MIN(paidAt) AS d FROM meetly_payments WHERE delete_status = 'active' AND status = 'paid'", []],
            'meetly_clients' => ["SELECT MIN(registeredAt) AS d FROM meetly_clients WHERE delete_status = 'active'", []],
            'linkedin_flow_runs' => ["SELECT MIN(invitedAt) AS d FROM linkedin_flow_runs WHERE usersId = ? AND delete_status = 'active'", [$uid]],
            'studio_posts' => ["SELECT MIN(publishedAt) AS d FROM studio_posts WHERE usersId = ? AND delete_status = 'active'", [$uid]],
            'outreach_email_logs' => ["SELECT MIN(sentAt) AS d FROM outreach_email_logs WHERE usersId = ? AND delete_status = 'active'", [$uid]],
        ];
        $dates = [];
        try {
            $parts = array_filter($parts, fn ($p, $table) => $this->has($table), ARRAY_FILTER_USE_BOTH);
            $dates = array_merge($dates, $this->mins(DB::connection(), array_values($parts)));
        } catch (Throwable $e) {
            Log::warning('Dashboard reports: the first day could not be read: ' . $e->getMessage());
        }
        try {
            $rg = array_filter([
                'rg_business_inquiries' => ['SELECT MIN(created_at) AS d FROM rg_business_inquiries', []],
                'rg_owners' => ['SELECT MIN(created_at) AS d FROM rg_owners', []],
            ], fn ($p, $table) => $this->hasRg($table), ARRAY_FILTER_USE_BOTH);
            foreach (array_filter($this->mins(RgDb::conn(), array_values($rg))) as $d) {
                $dates[] = Carbon::parse($d, 'UTC')->setTimezone(self::TZ)->format('Y-m-d H:i:s');   // the site writes UTC
            }
        } catch (Throwable $e) {
            Log::warning('Dashboard reports: the first TouristGuidePh day could not be read: ' . $e->getMessage());
        }
        $dates = array_filter($dates);
        if (! $dates) {
            return null;
        }
        $first = min(array_map(fn ($d) => Carbon::parse(substr((string) $d, 0, 10), self::TZ)->startOfDay(), $dates));

        return $first->lte($this->end) ? max($first, $cap) : null;
    }

    /** MIN() of several sources in one round trip (one query each if the union fails). */
    private function mins(ConnectionInterface $c, array $parts): array
    {
        if (! $parts) {
            return [];
        }
        try {
            $sql = 'SELECT d FROM (' . implode(' UNION ALL ', array_column($parts, 0)) . ') x';

            return array_column($c->select($sql, array_merge(...array_column($parts, 1))), 'd');
        } catch (Throwable $e) {
            $out = [];
            foreach ($parts as [$sql, $bindings]) {
                try {
                    $out[] = $c->selectOne($sql, $bindings)?->d;
                } catch (Throwable $e2) {
                    // that source is left out of the first day
                }
            }

            return $out;
        }
    }

    private function bucket(string $day): string
    {
        return $this->unit === 'week' ? Carbon::parse($day, self::TZ)->startOfWeek(Carbon::MONDAY)->format('Y-m-d') : $day;
    }

    /** The queried span: the period before (for the change) and the range. */
    private function window(): array
    {
        return [($this->prevStart ?? $this->start)->format('Y-m-d H:i:s'), $this->end->format('Y-m-d H:i:s')];
    }

    private function inRange(): array
    {
        return [$this->start->format('Y-m-d H:i:s'), $this->end->format('Y-m-d H:i:s')];
    }

    private static function utc(array $span): array
    {
        return array_map(fn ($s) => Carbon::parse($s, self::TZ)->utc()->format('Y-m-d H:i:s'), $span);
    }

    private function before(): string
    {
        return 'the ' . $this->days . ' days before';
    }

    // ==================== tables ====================

    private function has(string $table): bool
    {
        $this->tables ??= $this->tableList(DB::connection(), [
            'ecom_orders', 'ecom_refund_requests', 'as_orders', 'anisystem_users', 'anisystem_subscriptions',
            'games_players', 'games_player_activity', 'games_payments', 'streamr_clients', 'meetly_payments', 'meetly_clients',
            'linkedin_flow_runs', 'linkedin_flows', 'studio_posts', 'studio_post_targets', 'studio_brands', 'studio_link_clicks',
            'studio_short_links', 'studio_account_stats', 'studio_accounts', 'outreach_email_logs', 'outreach_leads',
        ]);

        return isset($this->tables[strtolower($table)]);
    }

    private function hasRg(string $table): bool
    {
        $this->rgTables ??= $this->tableList(RgDb::conn(), ['rg_business_inquiries', 'rg_owners', 'rg_trips', 'rg_gp_topups']);

        return isset($this->rgTables[strtolower($table)]);
    }

    /** Which of these tables exist, in one query. */
    private function tableList(ConnectionInterface $c, array $names): array
    {
        $marks = implode(', ', array_fill(0, count($names), '?'));
        $driver = $c->getDriverName();
        if ($driver === 'sqlite') {
            $rows = $c->select("SELECT name AS n FROM sqlite_master WHERE type = 'table' AND name IN ($marks)", $names);
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            $rows = $c->select("SELECT table_name AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ($marks)", $names);
        } else {
            $rows = array_map(fn ($n) => (object) ['n' => $n], array_values(array_filter($names, fn ($n) => $c->getSchemaBuilder()->hasTable($n))));
        }
        $out = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            $out[strtolower((string) reset($r))] = true;
        }

        return $out;
    }

    /** A section's core tables: without them the section cannot be built. */
    private function need(array $tables, bool $rg = false): void
    {
        foreach ($tables as $t) {
            if (! ($rg ? $this->hasRg($t) : $this->has($t))) {
                throw new RuntimeException('the table ' . $t . ' does not exist');
            }
        }
    }

    // ==================== queries ====================

    /** "Y-m-d" of a stored time; $utc for the Resort Guru site's UTC times. */
    private static function day(string $column, ConnectionInterface $c, bool $utc = false): string
    {
        if (! $utc) {
            return 'DATE(' . $column . ')';
        }

        return $c->getDriverName() === 'sqlite' ? 'DATE(' . $column . ", '+8 hours')" : 'DATE(DATE_ADD(' . $column . ', INTERVAL 8 HOUR))';
    }

    /**
     * Per day over the window: ['n' => [day => count], ...extra measures]. $measures: name => SQL aggregate.
     *
     * @param  \Illuminate\Database\Query\Builder  $q
     */
    private function perDay($q, string $column, array $measures = ['n' => 'COUNT(*)'], bool $utc = false, ?array $span = null): array
    {
        $span ??= $this->window();
        $select = [self::day($column, $q->getConnection(), $utc) . ' as d'];
        foreach ($measures as $name => $sql) {
            $select[] = $sql . ' as ' . $name;
        }
        $out = array_fill_keys(array_keys($measures), []);
        foreach ($q->whereBetween($column, $utc ? self::utc($span) : $span)->selectRaw(implode(', ', $select))->groupBy('d')->get() as $row) {
            $day = substr((string) $row->d, 0, 10);
            foreach ($measures as $name => $sql) {
                $out[$name][$day] = ($out[$name][$day] ?? 0) + ($name === 'n' ? (int) $row->{$name} : (float) $row->{$name});
            }
        }

        return $out;
    }

    /** The e-commerce rows of every business that logs its sales there, read once: sales, refunds, payments to check. */
    private function ecom(): array
    {
        if ($this->ecom !== null) {
            return $this->ecom;
        }
        $out = ['sales' => [], 'refunds' => [], 'waiting' => [], 'missing' => ! $this->has('ecom_orders')];
        if ($out['missing']) {
            return $this->ecom = $out;
        }
        $biz = $this->ecomBusiness('orderNumber');
        $rows = DB::table('ecom_orders')->where('deleteStatus', 1)->whereIn('orderStatus', ['complete', 'refunded'])
            ->whereBetween('created_at', $this->window())
            ->selectRaw('DATE(created_at) as d, ' . $biz . ' as b, COUNT(*) as n, SUM(grandTotal) as amt')->groupBy('d', 'b')->get();
        foreach ($rows as $r) {
            $day = substr((string) $r->d, 0, 10);
            $out['sales'][$r->b]['n'][$day] = ($out['sales'][$r->b]['n'][$day] ?? 0) + (int) $r->n;
            $out['sales'][$r->b]['amt'][$day] = ($out['sales'][$r->b]['amt'][$day] ?? 0) + (float) $r->amt;
        }
        if ($this->has('ecom_refund_requests')) {
            $rows = DB::table('ecom_refund_requests as r')->join('ecom_orders as o', 'o.id', '=', 'r.orderId')
                ->where('r.deleteStatus', 1)->where('r.status', 'processed')->where('o.deleteStatus', 1)
                ->whereBetween('r.processedAt', $this->window())
                ->selectRaw('DATE(r.processedAt) as d, ' . $this->ecomBusiness('o.orderNumber') . ' as b, COUNT(*) as n, SUM(r.approvedAmount) as amt')
                ->groupBy('d', 'b')->get();
            foreach ($rows as $r) {
                $day = substr((string) $r->d, 0, 10);
                $out['refunds'][$r->b]['n'][$day] = ($out['refunds'][$r->b]['n'][$day] ?? 0) + (int) $r->n;
                $out['refunds'][$r->b]['amt'][$day] = ($out['refunds'][$r->b]['amt'][$day] ?? 0) + (float) $r->amt;
            }
        }
        $out['waiting'] = DB::table('ecom_orders')->where('deleteStatus', 1)->where('paymentVerificationStatus', 'pending')
            ->where(fn ($q) => $q->where('orderStatus', 'pending')->orWhereNull('orderStatus'))
            ->selectRaw($biz . ' as b, COUNT(*) as n')->groupBy('b')->pluck('n', 'b')->map(fn ($n) => (int) $n)->all();

        return $this->ecom = $out;
    }

    /** Which business an e-commerce order belongs to, by its order number. */
    private function ecomBusiness(string $column): string
    {
        $prefixes = [
            rtrim((string) config('games.salpakan.ecom_order_prefix', 'SAL'), '-') . '-' => 'games',
            rtrim((string) config('streamr.order_prefix', 'STR-'), '-') . '-' => 'streamr',
            rtrim((string) config('meetly.order_prefix', 'MLY'), '-') . '-' => 'meetly',
            'ANI-' => 'anee',   // anee.io's checkout before 2026-09-30
        ];
        $sql = 'CASE';
        foreach ($prefixes as $prefix => $key) {
            $sql .= ' WHEN ' . $column . " LIKE '" . preg_replace('/[^A-Za-z0-9-]/', '', $prefix) . "%' THEN '" . $key . "'";
        }

        return $sql . " ELSE 'store' END";
    }

    // ==================== the businesses ====================

    private function anee(): array
    {
        $this->need(['as_orders', 'anisystem_users']);
        $money = [];
        $paid = [];
        $other = [];
        $rows = DB::table('as_orders')->where('status', 'approved')->whereBetween('approvedAt', $this->window())
            ->selectRaw('DATE(approvedAt) as d, currency as c, COUNT(*) as n, SUM(total) as amt')->groupBy('d', 'c')->get();
        foreach ($rows as $r) {
            $day = substr((string) $r->d, 0, 10);
            $currency = strtoupper((string) ($r->c ?: 'PHP'));
            if ($currency === 'PHP') {
                $money[$day] = ($money[$day] ?? 0) + (float) $r->amt;
                $paid[$day] = ($paid[$day] ?? 0) + (int) $r->n;
            } elseif ($day >= $this->start->format('Y-m-d')) {
                $other[$currency]['n'] = ($other[$currency]['n'] ?? 0) + (int) $r->n;
                $other[$currency]['amt'] = ($other[$currency]['amt'] ?? 0) + (float) $r->amt;
            }
        }
        $old = $this->ecom()['sales']['anee'] ?? null;   // the old checkout's ANI- orders
        foreach ($old['amt'] ?? [] as $day => $amt) {
            $money[$day] = ($money[$day] ?? 0) + $amt;
            $paid[$day] = ($paid[$day] ?? 0) + ($old['n'][$day] ?? 0);
        }

        $users = DB::table('anisystem_users')->where('deleteStatus', 1)->where('status', '!=', 'pending')->whereNotIn('email', self::ANEE_SYSTEM_EMAILS);
        $signups = $this->perDay($users, 'created_at')['n'];

        $sql = "SELECT (SELECT COUNT(*) FROM as_orders WHERE status = 'review') AS review";
        $bindings = [];
        if ($this->has('anisystem_subscriptions')) {
            $sql .= ", (SELECT COUNT(DISTINCT userId) FROM anisystem_subscriptions WHERE deleteStatus = 1 AND status = 'active' AND price > 0 AND (expiresAt IS NULL OR expiresAt > ?)) AS paying";
            $bindings[] = $this->now->format('Y-m-d H:i:s');
        }
        $now = DB::selectOne($sql, $bindings);
        $review = (int) $now->review;

        $tiles = [
            $this->moneyTile('money', 'Money in', $money, $this->sum($paid), 'paid order'),
            ['key' => 'members', 'label' => 'New members', 'value' => $this->cur($signups), 'format' => 'count',
                'change' => $this->changeOf($signups), 'note' => 'Sign-ups with a confirmed email'],
        ];
        if (isset($now->paying)) {
            $tiles[] = ['key' => 'paying', 'label' => 'On a paid plan now', 'value' => (int) $now->paying, 'format' => 'count', 'note' => 'Members whose paid plan has not ended'];
        }
        $tiles[] = $this->waitTile('review', 'Orders to check', $review, 'payment proofs waiting for your OK', 'No payment proofs waiting');

        $note = null;
        if ($other) {
            $bits = [];
            foreach ($other as $currency => $o) {
                $bits[] = self::num($o['n']) . ' ' . ($o['n'] === 1 ? 'order' : 'orders') . ' paid in ' . $currency . ' (' . self::peso($o['amt'], $currency) . ')';
            }
            $note = 'anee.io: ' . implode(', ', $bits) . ' in this range ' . (count($bits) === 1 && reset($other)['n'] === 1 ? 'is' : 'are') . ' not added: anee.io keeps no peso value for them.';
        }

        return [
            'money' => $money, 'paid' => $paid, 'signups' => $signups, 'waiting' => $review, 'moneyNote' => $note,
            'tiles' => $tiles,
            'chart' => $this->chart('New members', 'Sign-ups with a confirmed email', 'count', $signups, 'bx-user-plus',
                'New members show here once people sign up on anee.io and confirm their email.'),
            'note' => $note,
        ];
    }

    private function tgph(): array
    {
        $this->need(['rg_business_inquiries'], true);
        $q = RgDb::table('rg_business_inquiries')->where(fn ($w) => $w->where('status', '!=', 'spam')->orWhereNull('status'));
        $inquiries = $this->perDay($q, 'created_at', ['n' => 'COUNT(*)'], true)['n'];

        $sql = "SELECT (SELECT COUNT(*) FROM rg_business_inquiries WHERE status = 'new') AS fresh";
        if ($this->hasRg('rg_gp_topups')) {
            $sql .= ", (SELECT COUNT(*) FROM rg_gp_topups WHERE status = 'pending') AS topups";
        }
        $now = RgDb::conn()->selectOne($sql);
        $fresh = (int) $now->fresh;
        $topups = (int) ($now->topups ?? 0);

        $accounts = $this->hasRg('rg_owners') ? $this->perDay(RgDb::table('rg_owners'), 'created_at', ['n' => 'COUNT(*)'], true)['n'] : null;
        $trips = $this->hasRg('rg_trips') ? (int) RgDb::table('rg_trips')->whereBetween('created_at', self::utc($this->inRange()))->count() : null;
        $money = [];
        $paid = [];
        if ($this->hasRg('rg_gp_topups')) {
            // reviewed_at is written by this app (Philippine time); php_amount is whole pesos
            $t = $this->perDay(RgDb::table('rg_gp_topups')->where('status', 'approved'), 'reviewed_at', ['n' => 'COUNT(*)', 'amt' => 'SUM(php_amount)']);
            $money = $t['amt'];
            $paid = $t['n'];
        }

        $tiles = [
            ['key' => 'inquiries', 'label' => 'Inquiries', 'value' => $this->cur($inquiries), 'format' => 'count',
                'change' => $this->changeOf($inquiries), 'note' => 'From businesses that want to be listed (spam left out)'],
            $this->waitTile('fresh', $topups ? 'To answer or check' : 'Inquiries to answer', $fresh + $topups,
                $topups ? self::num($fresh) . ' new ' . ($fresh === 1 ? 'inquiry' : 'inquiries') . ', ' . self::num($topups) . ' Gold Points ' . ($topups === 1 ? 'top-up' : 'top-ups') . ' to check' : 'new, not answered yet',
                'No new inquiries waiting'),
        ];
        if ($accounts !== null) {
            $tiles[] = ['key' => 'accounts', 'label' => 'New accounts', 'value' => $this->cur($accounts), 'format' => 'count',
                'change' => $this->changeOf($accounts), 'note' => 'Businesses and travelers who signed up'];
        }
        if (array_sum($money) > 0) {
            $tiles[] = $this->moneyTile('money', 'Gold Points sold', $money, $this->sum($paid), 'top-up');
        } elseif ($trips !== null) {
            $tiles[] = ['key' => 'trips', 'label' => 'Trips planned', 'value' => $trips, 'format' => 'count', 'note' => 'Made with the trip planner in this range'];
        }

        return [
            'money' => $money, 'paid' => $paid, 'signups' => $accounts ?? [], 'waiting' => $fresh + $topups,
            'tiles' => $tiles,
            'chart' => $this->chart('Inquiries', 'From businesses that want to be listed', 'count', $inquiries, 'bx-envelope',
                'Inquiries show here when businesses send the "get listed" form on the site.'),
        ];
    }

    private function games(): array
    {
        $this->need(['games_players']);
        $sales = $this->ecom()['sales']['games'] ?? ['n' => [], 'amt' => []];
        $players = $this->perDay(DB::table('games_players')->where('delete_status', 'active'), 'registeredAt')['n'];
        $parts = [];
        $bindings = [];
        if ($this->has('games_player_activity')) {
            $parts[] = "(SELECT COUNT(DISTINCT remotePlayerId) FROM games_player_activity WHERE delete_status = 'active' AND activityDate BETWEEN ? AND ?) AS played";
            array_push($bindings, $this->start->format('Y-m-d'), $this->end->format('Y-m-d'));
        }
        if ($this->has('games_payments')) {
            $parts[] = "(SELECT COUNT(*) FROM games_payments WHERE delete_status = 'active' AND status = 'review') AS review";
        }
        $now = $parts ? DB::selectOne('SELECT ' . implode(', ', $parts), $bindings) : (object) [];

        $tiles = [
            $this->moneyTile('money', 'Sales', $sales['amt'] ?? [], $this->sum($sales['n'] ?? []), 'paid order'),
            ['key' => 'players', 'label' => 'New players', 'value' => $this->cur($players), 'format' => 'count',
                'change' => $this->changeOf($players), 'note' => 'Accounts made in the games'],
        ];
        if (isset($now->played)) {
            $tiles[] = ['key' => 'played', 'label' => 'Players who played', 'value' => (int) $now->played, 'format' => 'count', 'note' => 'Played at least once in this range'];
        }
        $review = isset($now->review) ? (int) $now->review : 0;
        if (isset($now->review)) {
            $tiles[] = $this->waitTile('review', 'Payments to check', $review, 'website payments waiting for your OK', 'No website payments waiting');
        }

        return [
            'money' => $sales['amt'] ?? [], 'paid' => $sales['n'] ?? [], 'signups' => $players, 'waiting' => $review,
            'tiles' => $tiles,
            'chart' => $this->chart('New players', 'Accounts made in the games', 'count', $players, 'bx-joystick',
                'New players show here as the games sync their sign-ups (every 15 minutes).'),
        ];
    }

    private function streamr(): array
    {
        $this->need(['streamr_clients']);
        $ecom = $this->ecom();
        $sales = $ecom['sales']['streamr'] ?? ['n' => [], 'amt' => []];
        $clients = DB::table('streamr_clients')->where('delete_status', 'active')->whereNotIn('role', ['admin', 'super_admin']);
        $new = $this->perDay(clone $clients, 'registeredAt')['n'];
        $now = $this->now->format('Y-m-d H:i:s');
        $active = (clone $clients)->where(function ($q) use ($now) {
            $q->where(fn ($a) => $a->where('subscriptionState', 'active')
                ->where(fn ($b) => $b->where('isLifetime', true)->orWhereNull('expiresAt')->orWhere('expiresAt', '>', $now)))
                ->orWhere(fn ($g) => $g->where('subscriptionState', 'grace')
                    ->where(fn ($b) => $b->whereNull('graceUntil')->orWhere('graceUntil', '>', $now)));
        })->count();
        $review = (int) ($ecom['waiting']['streamr'] ?? 0);

        return [
            'money' => $sales['amt'] ?? [], 'paid' => $sales['n'] ?? [], 'signups' => $new, 'waiting' => $review,
            'tiles' => [
                $this->moneyTile('money', 'Sales', $sales['amt'] ?? [], $this->sum($sales['n'] ?? []), 'paid order'),
                ['key' => 'active', 'label' => 'Active clients', 'value' => (int) $active, 'format' => 'count', 'note' => 'On a plan now (grace days included)'],
                ['key' => 'clients', 'label' => 'New clients', 'value' => $this->cur($new), 'format' => 'count',
                    'change' => $this->changeOf($new), 'note' => 'Registered on Streamr'],
                $this->waitTile('review', 'Payments to check', $review, 'receipts waiting for your OK', 'No receipts waiting'),
            ],
            'chart' => $this->chart('Sales', 'Plans and credits paid', 'money', $sales['amt'] ?? [], 'bx-receipt',
                'Sales show here once a Streamr payment is approved.'),
        ];
    }

    private function meetly(): array
    {
        $this->need(['meetly_payments', 'meetly_clients']);
        $money = [];
        $paid = [];
        $rows = DB::table('meetly_payments')->where('delete_status', 'active')->where('status', 'paid')->whereBetween('paidAt', $this->window())
            ->selectRaw('DATE(paidAt) as d, currency as c, COUNT(*) as n, SUM(amount) as amt')->groupBy('d', 'c')->get();
        $other = 0;
        foreach ($rows as $r) {
            $day = substr((string) $r->d, 0, 10);
            if (strtoupper((string) ($r->c ?: 'PHP')) !== 'PHP') {
                $other += $day >= $this->start->format('Y-m-d') ? (int) $r->n : 0;
                continue;
            }
            $money[$day] = ($money[$day] ?? 0) + (float) $r->amt;
            $paid[$day] = ($paid[$day] ?? 0) + (int) $r->n;
        }
        $new = $this->perDay(DB::table('meetly_clients')->where('delete_status', 'active'), 'registeredAt')['n'];
        $now = DB::selectOne("SELECT (SELECT COUNT(*) FROM meetly_payments WHERE delete_status = 'active' AND status = 'review') AS review,
            (SELECT COUNT(*) FROM meetly_clients WHERE delete_status = 'active' AND status = 'active' AND plan <> 'free' AND (planEndsAt IS NULL OR planEndsAt > ?)) AS paying",
            [$this->now->format('Y-m-d H:i:s')]);
        $review = (int) $now->review;

        return [
            'money' => $money, 'paid' => $paid, 'signups' => $new, 'waiting' => $review,
            'moneyNote' => $other ? 'Meetly: ' . self::num($other) . ' ' . ($other === 1 ? 'payment' : 'payments') . ' not in pesos are not added.' : null,
            'tiles' => [
                $this->moneyTile('money', 'Payments', $money, $this->sum($paid), 'payment'),
                ['key' => 'paying', 'label' => 'Paying clients', 'value' => (int) $now->paying, 'format' => 'count', 'note' => 'On a paid plan now'],
                ['key' => 'clients', 'label' => 'New clients', 'value' => $this->cur($new), 'format' => 'count',
                    'change' => $this->changeOf($new), 'note' => 'Registered on Meetly'],
                $this->waitTile('review', 'Payments to check', $review, 'receipts the AI passed to you', 'No receipts waiting'),
            ],
            'chart' => $this->chart('Payments', 'Plans and hour packs paid', 'money', $money, 'bx-receipt',
                'Payments show here once a Meetly checkout is paid.'),
        ];
    }

    private function linkedin(): array
    {
        $this->need(['linkedin_flow_runs', 'linkedin_flows']);
        [$a, $b] = $this->window();
        $u = $this->userId;
        $flows = "flowId IN (SELECT id FROM linkedin_flows WHERE usersId = ? AND delete_status = 'active')";
        $base = "FROM linkedin_flow_runs WHERE usersId = ? AND delete_status = 'active' AND $flows";
        $rows = DB::select("SELECT 'invites' AS k, DATE(invitedAt) AS d, COUNT(*) AS n $base AND invitedAt BETWEEN ? AND ? GROUP BY DATE(invitedAt)
            UNION ALL SELECT 'accepted', DATE(connectedAt), COUNT(*) $base AND invitedAt IS NOT NULL AND connectedAt BETWEEN ? AND ? GROUP BY DATE(connectedAt)
            UNION ALL SELECT 'replies', DATE(replyAt), COUNT(*) $base AND replyAt BETWEEN ? AND ? GROUP BY DATE(replyAt)",
            [$u, $u, $a, $b, $u, $u, $a, $b, $u, $u, $a, $b]);
        $s = ['invites' => [], 'accepted' => [], 'replies' => []];
        foreach ($rows as $r) {
            $day = substr((string) $r->d, 0, 10);
            $s[$r->k][$day] = ($s[$r->k][$day] ?? 0) + (int) $r->n;
        }
        [$ra, $rb] = $this->inRange();
        $cohort = DB::selectOne("SELECT COUNT(*) AS sent, SUM(CASE WHEN connectedAt IS NOT NULL THEN 1 ELSE 0 END) AS accepted $base AND invitedAt BETWEEN ? AND ?", [$u, $u, $ra, $rb]);
        $sent = (int) $cohort->sent;
        $acceptedOfSent = (int) $cohort->accepted;

        return [
            'tiles' => [
                ['key' => 'invites', 'label' => 'Connect requests sent', 'value' => $this->cur($s['invites']), 'format' => 'count',
                    'change' => $this->changeOf($s['invites']), 'note' => 'By your flows'],
                ['key' => 'accepted', 'label' => 'Accepted', 'value' => $this->cur($s['accepted']), 'format' => 'count',
                    'rate' => $sent > 0 ? round($acceptedOfSent / $sent * 100, 1) : null,
                    'note' => $sent > 0 ? self::num($acceptedOfSent) . ' of the ' . self::num($sent) . ' sent in this range, so far' : 'No requests sent in this range'],
                ['key' => 'replies', 'label' => 'People who replied', 'value' => $this->cur($s['replies']), 'format' => 'count',
                    'change' => $this->changeOf($s['replies']), 'note' => 'To your flows\' messages'],
            ],
            'chart' => $this->chart('Accepted', 'Connect requests accepted', 'count', $s['accepted'], 'bx-user-check',
                'Numbers show once a flow sends connect requests and people accept them.'),
        ];
    }

    private function studio(): array
    {
        $this->need(['studio_post_targets', 'studio_posts']);
        $u = $this->userId;
        $posts = DB::table('studio_post_targets as t')->join('studio_posts as p', 'p.id', '=', 't.postId')
            ->where('p.usersId', $u)->where('p.delete_status', 'active')->where('t.delete_status', 'active')->where('t.status', 'published');
        if ($this->has('studio_brands')) {
            $posts->whereIn('p.brandId', DB::table('studio_brands')->where('delete_status', 'active')->select('id'));
        }
        $published = $this->perDay($posts, 't.publishedAt')['n'];

        $clicks = null;
        if ($this->has('studio_link_clicks') && $this->has('studio_short_links')) {
            $c = DB::table('studio_link_clicks as c')->join('studio_short_links as l', 'l.id', '=', 'c.linkId')
                ->leftJoin('studio_posts as p', 'p.id', '=', 'l.postId')
                ->where('l.usersId', $u)->where('l.delete_status', 'active')->where('c.isBot', false)
                ->where(fn ($w) => $w->whereNull('p.id')->orWhere('p.delete_status', 'active'));
            $clicks = $this->perDay($c, 'c.clickedAt')['n'];
        }
        $followers = $this->has('studio_account_stats') && $this->has('studio_accounts') ? $this->followersGained() : null;

        $tiles = [
            ['key' => 'published', 'label' => 'Posts published', 'value' => $this->cur($published), 'format' => 'count',
                'change' => $this->changeOf($published), 'note' => 'One per platform a post went out on'],
        ];
        if ($clicks !== null) {
            $tiles[] = ['key' => 'clicks', 'label' => 'Link clicks', 'value' => $this->cur($clicks), 'format' => 'count',
                'change' => $this->changeOf($clicks), 'note' => 'On your tracked links (bots left out)'];
        }
        if ($followers !== null) {
            $tiles[] = ['key' => 'followers', 'label' => 'Followers gained', 'value' => $followers['gained'], 'format' => 'signed',
                'note' => $followers['pages'] ? 'Across ' . self::num($followers['pages']) . ' connected ' . ($followers['pages'] === 1 ? 'page' : 'pages') . ' (every admin\'s)' : 'No page counts read in this range'];
        }

        return [
            'tiles' => $tiles,
            'chart' => $this->chart('Posts published', 'One per platform a post went out on', 'count', $published, 'bx-movie-play',
                'Numbers show once your scheduled posts go out.'),
        ];
    }

    /** Followers gained in the range on the connected pages: each page's last count minus the one before the range (or its first). */
    private function followersGained(): array
    {
        $from = $this->start->format('Y-m-d');
        $to = $this->end->copy()->addDay()->format('Y-m-d');
        $accounts = DB::table('studio_accounts')->where('delete_status', 'active')->select('id');
        $rows = DB::table('studio_account_stats')->where('delete_status', 'active')->whereNotNull('followers')
            ->whereIn('accountId', $accounts)->where('statDate', '>=', $from)->where('statDate', '<', $to)
            ->orderBy('statDate')->get(['accountId', 'followers']);
        if ($rows->isEmpty()) {
            return ['gained' => 0, 'pages' => 0];
        }
        $last = DB::table('studio_account_stats')->where('delete_status', 'active')->whereNotNull('followers')
            ->whereIn('accountId', $accounts)->where('statDate', '<', $from)->groupBy('accountId')->selectRaw('accountId, MAX(statDate) as m');
        $before = DB::table('studio_account_stats as s')->joinSub($last, 'b', fn ($j) => $j->on('b.accountId', '=', 's.accountId')->on('b.m', '=', 's.statDate'))
            ->where('s.delete_status', 'active')->pluck('s.followers', 's.accountId');
        $first = [];
        $latest = [];
        foreach ($rows as $r) {
            $first[$r->accountId] ??= (int) $r->followers;
            $latest[$r->accountId] = (int) $r->followers;
        }
        $gained = 0;
        foreach ($latest as $id => $n) {
            $gained += $n - (isset($before[$id]) ? (int) $before[$id] : $first[$id]);
        }

        return ['gained' => $gained, 'pages' => count($latest)];
    }

    private function leadfinder(): array
    {
        $this->need(['outreach_email_logs', 'outreach_leads']);
        $u = $this->userId;
        $logs = fn () => DB::table('outreach_email_logs as g')->join('outreach_leads as l', fn ($j) => $j->on('l.id', '=', 'g.leadId')->where('l.delete_status', 'active'))
            ->where('g.usersId', $u)->where('g.delete_status', 'active')->whereIn('g.status', ['sent', 'bounced'])->whereNotNull('g.sentAt');
        $sent = $this->perDay($logs(), 'g.sentAt')['n'];
        [$a, $b] = $this->inRange();
        $cohort = $logs()->whereBetween('g.sentAt', [$a, $b])
            ->selectRaw("COUNT(DISTINCT g.leadId) as emailed, COUNT(DISTINCT CASE WHEN l.outreachStatus = 'replied' THEN g.leadId END) as replied,
                (SELECT COUNT(*) FROM outreach_leads f WHERE f.usersId = ? AND f.delete_status = 'active' AND f.created_at BETWEEN ? AND ?) as found", [$u, $a, $b])
            ->first();
        $emailed = (int) $cohort->emailed;
        $replied = (int) $cohort->replied;

        return [
            'tiles' => [
                ['key' => 'sent', 'label' => 'Emails sent', 'value' => $this->cur($sent), 'format' => 'count',
                    'change' => $this->changeOf($sent),
                    'note' => $emailed > 0 ? 'To ' . self::num($emailed) . ' ' . ($emailed === 1 ? 'business' : 'businesses') : 'By your flows'],
                ['key' => 'replied', 'label' => 'Businesses that replied', 'value' => $replied, 'format' => 'count',
                    'rate' => $emailed > 0 ? round($replied / $emailed * 100, 1) : null,
                    'note' => $emailed > 0 ? 'Of the ' . self::num($emailed) . ' emailed in this range' : 'Nobody was emailed in this range'],
                ['key' => 'found', 'label' => 'Leads found', 'value' => (int) $cohort->found, 'format' => 'count', 'note' => 'Businesses added from Google Maps'],
            ],
            'chart' => $this->chart('Emails sent', 'By your flows (bounced ones included)', 'count', $sent, 'bx-envelope',
                'Numbers show once a flow is on and its emails go out.'),
        ];
    }

    private function store(): array
    {
        $this->need(['ecom_orders']);
        $ecom = $this->ecom();
        $sales = $ecom['sales']['store'] ?? ['n' => [], 'amt' => []];
        $refunds = $ecom['refunds']['store'] ?? ['n' => [], 'amt' => []];
        $gross = $this->sum($sales['amt'] ?? []);
        $orders = $this->sum($sales['n'] ?? []);
        $back = $this->sum($refunds['amt'] ?? []);
        $backN = $this->sum($refunds['n'] ?? []);
        $net = ['cur' => $gross['cur'] - $back['cur'], 'prev' => $gross['prev'] - $back['prev']];
        $waiting = (int) ($ecom['waiting']['store'] ?? 0);

        return [
            'money' => $sales['amt'] ?? [], 'paid' => $sales['n'] ?? [], 'waiting' => $waiting,
            'refunds' => $back['cur'],
            'tiles' => [
                ['key' => 'net', 'label' => 'Net sales', 'value' => round($net['cur'], 2), 'format' => 'money',
                    'change' => $this->change($net['cur'], $net['prev']), 'note' => 'Sales minus refunds'],
                ['key' => 'orders', 'label' => 'Orders', 'value' => $orders['cur'], 'format' => 'count',
                    'change' => $waiting ? null : $this->change($orders['cur'], $orders['prev']),
                    'status' => $waiting ? 'warning' : null,
                    'note' => $waiting ? self::num($waiting) . ' ' . ($waiting === 1 ? 'payment' : 'payments') . ' waiting for your check' : 'Paid and completed'],
                ['key' => 'average', 'label' => 'Average order', 'value' => $orders['cur'] > 0 ? round($gross['cur'] / $orders['cur'], 2) : null, 'format' => 'money',
                    'note' => $orders['cur'] > 0 ? 'Before refunds' : 'No orders in this range'],
                ['key' => 'refunds', 'label' => 'Refunds', 'value' => round($back['cur'], 2), 'format' => 'money',
                    'note' => $backN['cur'] > 0 ? self::num($backN['cur']) . ' ' . ($backN['cur'] === 1 ? 'refund' : 'refunds') . ' paid back' : 'None paid back in this range'],
            ],
            'chart' => $this->chart('Sales', 'Before refunds', 'money', $sales['amt'] ?? [], 'bx-shopping-bag',
                'Sales show here once store orders are paid and completed.'),
        ];
    }

    // ==================== pieces ====================

    /** The section's name, icon and link. */
    private function section(string $key): array
    {
        $img = ['anee' => 'anee.svg', 'tgph' => 'touristguideph.svg', 'games' => 'dragonscale-games.svg', 'streamr' => 'streamr.svg',
            'meetly' => 'meetly.svg', 'linkedin' => 'linkedin.svg'][$key] ?? null;
        $bx = ['studio' => 'bx-movie-play', 'leadfinder' => 'bx-target-lock', 'store' => 'bx-shopping-bag'][$key] ?? null;
        $route = ['anee' => 'anisenso-orders.index', 'tgph' => 'resort-guru.dashboard', 'games' => 'games-salpakan-reports.index',
            'streamr' => 'streamr-sales.index', 'meetly' => 'meetly.dashboard', 'linkedin' => 'linkedin-flows.index',
            'studio' => 'studio-flows.index', 'leadfinder' => 'outreach.aiflows', 'store' => 'ecom-reports.sales'][$key];
        $query = in_array($key, ['linkedin', 'studio', 'leadfinder'], true) ? '?tab=reports' : '';
        $link = null;
        try {
            $link = Route::has($route) ? route($route) . $query : null;
        } catch (Throwable $e) {
            $link = null;
        }

        return [
            'key' => $key, 'name' => self::NAMES[$key],
            'img' => $img ? asset('images/ventures/' . $img) : null, 'bx' => $bx,
            'link' => $link,
            'mine' => in_array($key, ['linkedin', 'studio', 'leadfinder'], true),
        ];
    }

    /** The totals of a per-day series in the range ('cur') and in the period before ('prev'). */
    private function sum(array $byDay): array
    {
        $from = $this->start->format('Y-m-d');
        $cur = 0;
        $before = 0;
        foreach ($byDay as $day => $v) {
            if ($day >= $from) {
                $cur += $v;
            } else {
                $before += $v;
            }
        }

        return ['cur' => $cur, 'prev' => $before];
    }

    /** The total of a per-day series in the range. */
    private function cur(array $byDay): int|float
    {
        return $this->sum($byDay)['cur'];
    }

    private function changeOf(array $byDay): ?array
    {
        $s = $this->sum($byDay);

        return $this->change($s['cur'], $s['prev']);
    }

    /** A per-day series summed into the range's buckets. */
    private function series(array $byDay): array
    {
        $out = array_fill_keys(array_keys($this->buckets), 0);
        $from = $this->start->format('Y-m-d');
        foreach ($byDay as $day => $v) {
            if ($day < $from) {
                continue;
            }
            $key = $this->bucket($day);
            if (isset($out[$key])) {
                $out[$key] += $v;
            }
        }

        return array_values(array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $out));
    }

    private function chart(string $title, string $sub, string $format, array $byDay, string $icon, string $hint): array
    {
        return ['title' => $title, 'sub' => $sub, 'format' => $format, 'data' => $this->series($byDay), 'icon' => $icon, 'hint' => $hint];
    }

    /** The change against the period before, as words (null for "All"). */
    private function change(float|int $cur, float|int $prev): ?array
    {
        if ($this->prevStart === null) {
            return null;
        }
        if ($prev == 0) {
            return $cur > 0 ? ['dir' => 'up', 'pct' => null, 'text' => 'none in ' . $this->before()] : ['dir' => 'same', 'pct' => null, 'text' => 'none in ' . $this->before() . ' either'];
        }
        $pct = round(($cur - $prev) / abs($prev) * 100, 1);
        $dir = $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'same');

        return ['dir' => $dir, 'pct' => $pct, 'text' => ($pct > 0 ? '+' : ($pct < 0 ? '−' : '')) . rtrim(rtrim(number_format(abs($pct), 1), '0'), '.') . '% vs ' . $this->before()];
    }

    private function moneyTile(string $key, string $label, array $money, array $count, string $what): array
    {
        $m = $this->sum($money);
        $n = (int) $count['cur'];

        return ['key' => $key, 'label' => $label, 'value' => round($m['cur'], 2), 'format' => 'money',
            'change' => $this->change($m['cur'], $m['prev']),
            'note' => $n ? self::num($n) . ' ' . $what . ($n === 1 ? '' : 's') : 'Nothing paid in this range'];
    }

    /** A "waiting for you" tile: the count now, with an icon and words. */
    private function waitTile(string $key, string $label, int $n, string $some, string $none): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $n, 'format' => 'count', 'now' => true,
            'status' => $n > 0 ? 'warning' : 'good', 'note' => $n > 0 ? ucfirst($some) : $none];
    }

    // ==================== all businesses ====================

    private function kpis(array $agg): array
    {
        $money = $this->total($agg, 'money');
        $paid = $this->total($agg, 'paid');
        $signups = $this->total($agg, 'signups');
        $waiting = 0;
        $where = [];
        foreach ($agg as $key => $a) {
            if (($a['waiting'] ?? 0) > 0) {
                $waiting += $a['waiting'];
                $where[] = self::NAMES[$key];
            }
        }
        $m = $this->sum($money);
        $p = $this->sum($paid);
        $s = $this->sum($signups);
        $joined = fn (array $names) => count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names) : (string) reset($names);

        return [
            ['key' => 'money', 'label' => 'Money in', 'value' => round($m['cur'], 2), 'format' => 'money',
                'change' => $this->change($m['cur'], $m['prev']), 'spark' => $this->series($money),
                'note' => 'Paid in pesos, before refunds'],
            ['key' => 'paid', 'label' => 'Paid orders', 'value' => (int) $p['cur'], 'format' => 'count',
                'change' => $this->change($p['cur'], $p['prev']), 'spark' => $this->series($paid),
                'note' => $p['cur'] > 0 ? 'Average ' . self::peso($m['cur'] / $p['cur']) . ' each' : 'Orders, payments and top-ups'],
            ['key' => 'signups', 'label' => 'New sign-ups', 'value' => (int) $s['cur'], 'format' => 'count',
                'change' => $this->change($s['cur'], $s['prev']), 'spark' => $this->series($signups),
                'note' => 'Members, players, clients and accounts'],
            ['key' => 'waiting', 'label' => 'Waiting for you', 'value' => $waiting, 'format' => 'count', 'now' => true,
                'status' => $waiting > 0 ? 'warning' : 'good',
                'note' => $waiting > 0 ? 'Payments and inquiries in ' . $joined($where) : 'Nothing waiting right now'],
        ];
    }

    /** A per-day series added up over the businesses that have it. */
    private function total(array $agg, string $what): array
    {
        $out = [];
        foreach ($agg as $a) {
            foreach ($a[$what] ?? [] as $day => $v) {
                $out[$day] = ($out[$day] ?? 0) + $v;
            }
        }

        return $out;
    }

    private function moneyBlock(array $agg): array
    {
        $series = [];
        $totals = [];
        $notes = [];
        $failed = [];
        foreach (self::MONEY as $key) {
            if (! isset($agg[$key])) {
                $failed[] = self::NAMES[$key];
                continue;
            }
            $amt = $this->sum($agg[$key]['money'] ?? []);
            $n = $this->sum($agg[$key]['paid'] ?? []);
            $series[$key] = $this->series($agg[$key]['money'] ?? []);
            $totals[] = ['key' => $key, 'name' => self::NAMES[$key], 'amount' => round($amt['cur'], 2), 'orders' => (int) $n['cur']];
            if (! empty($agg[$key]['moneyNote'])) {
                $notes[] = $agg[$key]['moneyNote'];
            }
        }
        usort($totals, fn ($x, $y) => $y['amount'] <=> $x['amount']);
        $refunds = 0.0;
        $ecom = $this->ecom ?? ['refunds' => []];
        foreach (($ecom['refunds'] ?? []) as $biz => $r) {
            if ($biz !== 'meetly' && isset($agg[$biz])) {
                $refunds += $this->sum($r['amt'] ?? [])['cur'];
            }
        }
        if ($failed) {
            $notes[] = 'Not in these totals: ' . implode(', ', $failed) . ' (could not be loaded).';
        }

        return ['series' => $series, 'totals' => $totals, 'refunds' => round($refunds, 2), 'notes' => $notes];
    }

    private static function num(int|float $n): string
    {
        return number_format($n);
    }

    private static function peso(float|int $n, string $currency = 'PHP'): string
    {
        return ($currency === 'PHP' ? '₱' : ($currency === 'USD' ? '$' : $currency . ' ')) . number_format($n, abs($n) < 100 && floor($n) != $n ? 2 : 0);
    }
}
