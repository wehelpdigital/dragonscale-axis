<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoDaily;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Accounts\LeaveOut;
use App\Modules\SeoManager\Services\Behavior\SiteBehavior;
use App\Support\RgInsights;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * SEO Manager > Goals: how a site's visitors reach its goals (GA4 key events: sign-ups, leads,
 * sales, forms) and a list of what to change to get more of them.
 *
 * The numbers come from GA4 (the last 28 days, ending yesterday, against the 28 days before),
 * the site's visitor behaviour reports (clicks on sign-up / contact buttons against the forms sent,
 * rage clicks, searches with no results, scroll; Services\Behavior\SiteBehavior: TouristGuide.ph's
 * own, every other site's from DS AXIS's recording) and the site's last check (searches whose
 * visitors leave). From those, rules() writes a list on its own; ai() asks Claude for a better one, only
 * when the admin presses the button, and keeps it 12 hours. No numbers are ever made up: every
 * "why" quotes the data.
 */
class GoalAdvisor
{
    const DATA_TTL = 3600;          // the numbers: an hour (Refresh data reads them again)
    const AI_TTL = 43200;           // Claude's list: 12 hours (Write it again)
    const DAYS = 28;
    const MAX_ITEMS = 12;
    const TG = 'touristguideph';

    /** GA4's own events that are never a goal on their own. */
    const AUTO_EVENTS = ['page_view', 'session_start', 'first_visit', 'user_engagement', 'scroll', 'click', 'view_search_results',
        'file_download', 'video_start', 'video_progress', 'video_complete', 'form_start', 'first_open', 'screen_view', 'app_remove'];

    /** Event names that usually mean someone reached a goal. */
    const GOAL_NAME = '/(sign_?up|register|registration|generate_lead|lead|purchase|checkout|add_payment|booking|book_|reserve|inquiry|enquiry|contact|form_submit|subscribe|newsletter|trip_created|quote|request|apply|whatsapp|messenger|call_click|phone_click|order)/i';

    const LABELS = [
        'sign_up' => 'Sign-ups', 'signup' => 'Sign-ups', 'login' => 'Sign-ins', 'generate_lead' => 'Leads', 'purchase' => 'Purchases',
        'begin_checkout' => 'Checkouts started', 'add_to_cart' => 'Added to cart', 'add_payment_info' => 'Payment details added',
        'form_submit' => 'Forms sent', 'contact' => 'Contacts', 'subscribe' => 'Subscriptions', 'close_convert_lead' => 'Leads won',
        'qualify_lead' => 'Qualified leads', 'view_item' => 'Product views', 'file_download' => 'Downloads',
    ];

    const ZERO = ['sessions' => 0, 'engaged' => 0, 'seconds' => 0.0, 'keyEvents' => 0];

    const IMPACT = ['high' => 0, 'medium' => 1, 'low' => 2];
    const EFFORT = ['small' => 0, 'medium' => 1, 'large' => 2];

    public function __construct(private SeoSite $site, private SeoSetting $settings)
    {
    }

    public static function dataKey(SeoSite $site): string
    {
        return 'seo_goals:data:' . $site->id . ':' . md5((string) $site->ga4PropertyId . '|' . $site->url . '|' . $site->businessKey . '|' . json_encode(LeaveOut::groups($site)));
    }

    public static function aiKey(int $siteId): string
    {
        return 'seo_goals:ai:' . $siteId;
    }

    /** Claude's last list for the site (null = none yet, or older than 12 hours). Never calls Claude. */
    public static function cachedAi(int $siteId): ?array
    {
        $hit = Cache::get(self::aiKey($siteId));

        return is_array($hit) ? $hit : null;
    }

    public static function label(string $event): string
    {
        if (isset(self::LABELS[$event])) {
            return self::LABELS[$event];
        }
        if (isset(RgInsights::EVENT_LABELS[$event])) {
            return RgInsights::EVENT_LABELS[$event];
        }

        return ucfirst(trim(str_replace(['_', '-'], ' ', $event))) ?: $event;
    }

    /** Everything the Goals page shows, from the cache when it is under an hour old. */
    public function data(bool $fresh = false): array
    {
        $key = self::dataKey($this->site);
        if (!$fresh && is_array($hit = Cache::get($key))) {
            return $hit;
        }
        $out = $this->build();
        Cache::put($key, $out, self::DATA_TTL);

        return $out;
    }

    private function build(): array
    {
        $tz = 'Asia/Manila';
        $to = Carbon::now($tz)->subDay()->startOfDay();
        $from = $to->copy()->subDays(self::DAYS - 1);
        $prevTo = $from->copy()->subDay();
        $prevFrom = $prevTo->copy()->subDays(self::DAYS - 1);
        $range = [
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'prevFrom' => $prevFrom->toDateString(), 'prevTo' => $prevTo->toDateString(), 'days' => self::DAYS,
        ];

        $ga = $this->ga($range);
        $behaviour = $this->behaviour();
        $lastCheck = $this->lastCheck($ga);
        $rules = $this->rules($ga, $behaviour, $lastCheck);

        return [
            'site' => ['id' => $this->site->id, 'name' => $this->site->name, 'url' => $this->site->url, 'businessKey' => $this->site->businessKey],
            'range' => $range,
            'ga' => $ga,
            'behaviour' => $behaviour,
            'lastCheck' => $lastCheck,
            'rules' => $rules,
            'builtAt' => Carbon::now($tz)->format('Y-m-d H:i'),
        ];
    }

    /* ------------------------------------------------------------------ GA4 */

    private function ga(array $range): array
    {
        $out = ['status' => 'ok', 'message' => null, 'source' => 'live', 'keyEventsKnown' => false,
            'totals' => null, 'previous' => null, 'daily' => [], 'goals' => [], 'likelyGoals' => [], 'eventCount' => 0,
            'landing' => [], 'channels' => [], 'devices' => [], 'chance' => 'keyEvents'];

        $google = Google::for($this->settings)?->leavingOut(LeaveOut::groups($this->site));   // robot visits DS AXIS was told to leave out
        $out['leftOut'] = array_map([LeaveOut::class, 'label'], LeaveOut::groups($this->site));
        if (!$google) {
            $out['status'] = 'no_key';
            $out['message'] = 'Google Analytics is not connected: add the Google service account key in SEO Manager > Settings, then give its email Viewer access in GA4 (Admin > Property access management).';
        } elseif (!$this->site->ga4PropertyId) {
            $out['status'] = 'no_property';
            $out['message'] = 'This site has no GA4 property id yet: open SEO Manager > Sites, Edit this site and add it (GA4 Admin > Property details, a number like 345678901).';
        }
        if ($out['status'] !== 'ok') {
            return $this->savedGa($out, $range);
        }

        $pid = (string) $this->site->ga4PropertyId;
        $bySessions = ['metric' => ['metricName' => 'sessions'], 'desc' => true];
        try {
            $daily = $google->gaReportWithKeyEvents($pid, $range['prevFrom'], $range['to'], ['date'],
                ['sessions', 'engagedSessions', 'userEngagementDuration'], 120);
            $events = $google->gaReportWithKeyEvents($pid, $range['from'], $range['to'], ['eventName'], ['eventCount'], 100,
                ['metric' => ['metricName' => 'eventCount'], 'desc' => true]);
            $prevEvents = $google->gaReportWithKeyEvents($pid, $range['prevFrom'], $range['prevTo'], ['eventName'], ['eventCount'], 100,
                ['metric' => ['metricName' => 'eventCount'], 'desc' => true]);
            $landing = $google->gaReportWithKeyEvents($pid, $range['from'], $range['to'], ['landingPage'],
                ['sessions', 'engagementRate', 'userEngagementDuration'], 200, $bySessions);
            $channels = $google->gaReportWithKeyEvents($pid, $range['from'], $range['to'], ['sessionDefaultChannelGroup'],
                ['sessions', 'engagementRate'], 20, $bySessions);
            $devices = $google->gaReportWithKeyEvents($pid, $range['from'], $range['to'], ['deviceCategory'],
                ['sessions', 'engagementRate'], 10, $bySessions);
        } catch (\Throwable $e) {
            $out['status'] = 'error';
            $out['message'] = 'Google Analytics did not answer: ' . mb_substr((string) preg_replace('/^Google Analytics:\s*/', '', $e->getMessage()), 0, 300);

            return $this->savedGa($out, $range);
        }

        $known = false;
        foreach ([$daily, $events, $landing] as $rows) {
            if ($rows && array_key_exists('keyEvents', $rows[0])) {
                $known = true;
            }
        }
        $out['keyEventsKnown'] = $known;

        // totals and the day-by-day line (this period and the one before, side by side)
        $sum = ['cur' => self::ZERO, 'prev' => self::ZERO];
        $byDay = [];
        foreach ($daily as $d) {
            $day = Google::gaDate((string) $d['date']);
            $byDay[$day] = $d;
            $b = $day >= $range['from'] ? 'cur' : 'prev';
            $sum[$b]['sessions'] += (int) $d['sessions'];
            $sum[$b]['engaged'] += (int) $d['engagedSessions'];
            $sum[$b]['seconds'] += (float) $d['userEngagementDuration'];
            $sum[$b]['keyEvents'] += (int) ($d['keyEvents'] ?? 0);
        }
        $out['totals'] = $this->totals($sum['cur'], $known);
        $out['previous'] = $this->totals($sum['prev'], $known);
        $out['daily'] = $this->dailyLine($range, fn ($day) => isset($byDay[$day])
            ? ['sessions' => (int) $byDay[$day]['sessions'], 'keyEvents' => $known ? (int) ($byDay[$day]['keyEvents'] ?? 0) : null]
            : ['sessions' => 0, 'keyEvents' => $known ? 0 : null]);

        // goals = the events marked as key events; likely goals = goal-looking events that are not marked
        $prevByName = [];
        foreach ($prevEvents as $e) {
            $prevByName[(string) $e['eventName']] = $e;
        }
        foreach ($events as $e) {
            $name = (string) $e['eventName'];
            $out['eventCount'] += (int) $e['eventCount'];
            $p = $prevByName[$name] ?? null;
            $ke = (int) ($e['keyEvents'] ?? 0);
            $pke = (int) ($p['keyEvents'] ?? 0);
            if ($ke > 0 || $pke > 0) {
                $out['goals'][] = ['name' => $name, 'label' => self::label($name), 'keyEvents' => $ke, 'prevKeyEvents' => $pke,
                    'count' => (int) $e['eventCount'], 'prevCount' => (int) ($p['eventCount'] ?? 0)];
            } elseif (!in_array($name, self::AUTO_EVENTS, true) && preg_match(self::GOAL_NAME, $name)) {
                $out['likelyGoals'][] = ['name' => $name, 'label' => self::label($name), 'count' => (int) $e['eventCount']];
            }
        }
        foreach ($prevEvents as $p) {   // a goal reached before and not at all now
            $name = (string) $p['eventName'];
            if ((int) ($p['keyEvents'] ?? 0) > 0 && !collect($out['goals'])->contains('name', $name)) {
                $out['goals'][] = ['name' => $name, 'label' => self::label($name), 'keyEvents' => 0, 'prevKeyEvents' => (int) $p['keyEvents'],
                    'count' => 0, 'prevCount' => (int) $p['eventCount']];
            }
        }
        usort($out['goals'], fn ($a, $b) => [$b['keyEvents'], $b['prevKeyEvents']] <=> [$a['keyEvents'], $a['prevKeyEvents']]);
        $out['likelyGoals'] = array_slice($out['likelyGoals'], 0, 8);

        $siteRate = $out['totals']['rate'];
        $siteEr = $out['totals']['engagementRate'];
        $out['chance'] = $known && $siteRate > 0 ? 'keyEvents' : 'unengaged';
        $out['landing'] = $this->landingRows($landing, $out['chance'], (float) $siteRate);
        $out['channels'] = array_map(fn ($r) => $this->segment((string) $r['sessionDefaultChannelGroup'], $r, $known), $channels);
        $out['devices'] = array_map(fn ($r) => $this->segment(ucfirst((string) $r['deviceCategory']), $r, $known), $devices);
        $out['siteEngagementRate'] = $siteEr;

        return $out;
    }

    private function totals(array $t, bool $known): array
    {
        $s = (int) $t['sessions'];

        return [
            'sessions' => $s,
            'keyEvents' => $known ? (int) $t['keyEvents'] : null,
            'rate' => $known && $s > 0 ? round($t['keyEvents'] / $s, 4) : null,
            'engagementRate' => $s > 0 ? round($t['engaged'] / $s, 4) : null,
            'avgSeconds' => $s > 0 ? round($t['seconds'] / $s, 1) : null,
        ];
    }

    /** One entry per day of this period, each with the same day of the period before. */
    private function dailyLine(array $range, callable $value): array
    {
        $out = [];
        $day = Carbon::parse($range['from']);
        $prev = Carbon::parse($range['prevFrom']);
        for ($i = 0; $i < self::DAYS; $i++) {
            $d = $day->toDateString();
            $p = $prev->toDateString();
            $cur = $value($d);
            $before = $value($p);
            $out[] = ['day' => $d, 'prevDay' => $p, 'sessions' => $cur['sessions'], 'keyEvents' => $cur['keyEvents'],
                'prevSessions' => $before['sessions'], 'prevKeyEvents' => $before['keyEvents']];
            $day->addDay();
            $prev->addDay();
        }

        return $out;
    }

    private function segment(string $name, array $r, bool $known): array
    {
        $s = (int) $r['sessions'];
        $ke = $known ? (int) ($r['keyEvents'] ?? 0) : null;

        return ['name' => $name ?: '(not set)', 'sessions' => $s, 'engagementRate' => round((float) $r['engagementRate'], 4),
            'keyEvents' => $ke, 'rate' => $known && $s > 0 ? round($ke / $s, 4) : null];
    }

    /** Landing pages, biggest chance first: key events missed against the site's rate, else visits that did nothing. */
    private function landingRows(array $landing, string $chance, float $siteRate): array
    {
        $rows = [];
        foreach ($landing as $r) {
            $page = trim((string) $r['landingPage']);
            if (in_array($page, ['', '(not set)', '(other)'], true)) {
                continue;
            }
            $s = (int) $r['sessions'];
            if ($s <= 0) {
                continue;
            }
            $er = (float) $r['engagementRate'];
            $ke = array_key_exists('keyEvents', $r) ? (int) $r['keyEvents'] : null;
            $rate = $ke !== null ? round($ke / $s, 4) : null;
            $value = $chance === 'keyEvents'
                ? max(0, $s * $siteRate - (int) $ke)
                : $s * (1 - $er);
            $rows[] = ['page' => $page, 'url' => $this->absolute($page), 'sessions' => $s, 'engagementRate' => round($er, 4),
                'avgSeconds' => round((float) $r['userEngagementDuration'] / $s, 1), 'keyEvents' => $ke, 'rate' => $rate,
                'chance' => round($value, 1)];
        }
        usort($rows, fn ($a, $b) => [$b['chance'], $b['sessions']] <=> [$a['chance'], $a['sessions']]);

        return array_slice($rows, 0, 25);
    }

    /** Without a live GA4 answer: the totals the site's checks saved day by day (seo_daily), if any. */
    private function savedGa(array $out, array $range): array
    {
        $rows = SeoDaily::where('siteId', $this->site->id)
            ->whereBetween('day', [$range['prevFrom'], $range['to']])->get()
            ->keyBy(fn ($r) => substr((string) $r->day, 0, 10));
        if ($rows->isEmpty() || $rows->sum('gaSessions') <= 0) {
            $out['source'] = null;

            return $out;
        }
        $known = $rows->contains(fn ($r) => $r->gaKeyEvents !== null);
        $sum = ['cur' => self::ZERO, 'prev' => self::ZERO];
        foreach ($rows as $day => $r) {
            $b = $day >= $range['from'] ? 'cur' : 'prev';
            $sum[$b]['sessions'] += (int) $r->gaSessions;
            $sum[$b]['engaged'] += (int) $r->gaEngagedSessions;
            $sum[$b]['seconds'] += (float) $r->gaAvgEngagementSec * (int) $r->gaSessions;
            $sum[$b]['keyEvents'] += (int) $r->gaKeyEvents;
        }
        $out['source'] = 'saved';
        $out['keyEventsKnown'] = $known;
        $out['totals'] = $this->totals($sum['cur'], $known);
        $out['previous'] = $this->totals($sum['prev'], $known);
        $out['daily'] = $this->dailyLine($range, fn ($day) => isset($rows[$day])
            ? ['sessions' => (int) $rows[$day]->gaSessions, 'keyEvents' => $known ? (int) $rows[$day]->gaKeyEvents : null]
            : ['sessions' => 0, 'keyEvents' => $known ? 0 : null]);
        $out['siteEngagementRate'] = $out['totals']['engagementRate'];

        return $out;
    }

    /* ------------------------------------------------- visitor behaviour (SEO Manager > Visitor behavior) */

    private function behaviour(): array
    {
        // TouristGuide.ph records itself; another site once DS AXIS's recording is on its pages
        if (!SiteBehavior::isTouristGuide($this->site) && !SiteBehavior::seenAt($this->site)) {
            return ['applies' => false, 'available' => false];
        }
        $tz = 'Asia/Manila';
        $params = ['from' => Carbon::now($tz)->subDays(self::DAYS - 1)->toDateString(), 'to' => Carbon::now($tz)->toDateString()];
        $out = ['applies' => true, 'available' => false, 'errors' => [], 'kpis' => null, 'previous' => null,
            'funnel' => [], 'events' => [], 'noResults' => [], 'rage' => [], 'cta' => [], 'pages' => [], 'range' => $params];

        $get = function (string $report, array $extra = []) use ($params, &$out) {
            try {
                $res = SiteBehavior::get($this->site, $report, $params + $extra, 300);
            } catch (\Throwable $e) {
                $res = ['ok' => false, 'error' => $e->getMessage()];
            }
            if (empty($res['ok'])) {
                $out['errors'][$report] = mb_substr((string) ($res['error'] ?? 'Not available.'), 0, 300);

                return null;
            }

            return (array) ($res['data'] ?? []);
        };

        if ($d = $get('overview')) {
            $pick = fn ($k) => array_intersect_key((array) $k, array_flip(['visitors', 'sessions', 'views', 'bounce_rate', 'avg_scroll', 'read_rate', 'avg_session_s', 'pages_per_session']));
            $out['kpis'] = $pick($d['kpis'] ?? []);
            $out['previous'] = $pick($d['previous'] ?? []);
        }
        if ($d = $get('events')) {
            $out['funnel'] = array_values(array_map(fn ($s) => ['step' => (string) ($s['step'] ?? ''), 'n' => (int) ($s['n'] ?? 0)], (array) ($d['funnel'] ?? [])));
            $out['events'] = array_slice(array_values(array_map(fn ($e) => ['name' => (string) ($e['name'] ?? ''), 'label' => self::label((string) ($e['name'] ?? '')),
                'n' => (int) ($e['n'] ?? 0), 'sessions' => (int) ($e['sessions'] ?? 0)], (array) ($d['totals'] ?? []))), 0, 25);
            $out['noResults'] = array_slice(array_values(array_map(fn ($e) => ['label' => (string) ($e['label'] ?? ''), 'n' => (int) ($e['n'] ?? 0)], (array) ($d['no_results'] ?? []))), 0, 10);
            $out['rage'] = array_slice(array_values(array_map(fn ($e) => ['path' => (string) ($e['path'] ?? ''), 'text' => mb_substr((string) ($e['text'] ?? ''), 0, 80),
                'n' => (int) ($e['n'] ?? 0), 'heatmap' => $this->behaviourLink('heatmap', (string) ($e['path'] ?? ''))], (array) ($d['rage'] ?? []))), 0, 10);
            $out['cta'] = array_slice(array_values(array_map(fn ($e) => ['name' => (string) ($e['name'] ?? ''), 'label' => self::label((string) ($e['name'] ?? '')),
                'path' => (string) ($e['path'] ?? ''), 'n' => (int) ($e['n'] ?? 0)], (array) ($d['cta'] ?? []))), 0, 10);
        }
        if ($d = $get('pages', ['sort' => 'entries', 'dir' => 'desc', 'per' => 50])) {
            $out['pages'] = array_slice(array_values(array_map(fn ($r) => [
                'path' => (string) ($r['path'] ?? ''), 'title' => mb_substr((string) ($r['title'] ?? ''), 0, 120), 'type' => (string) ($r['type'] ?? ''),
                'views' => (int) ($r['views'] ?? 0), 'entries' => (int) ($r['entries'] ?? 0), 'avgSeconds' => (float) ($r['avg_s'] ?? 0),
                'avgScroll' => (float) ($r['avg_scroll'] ?? 0), 'readRate' => (float) ($r['read_rate'] ?? 0), 'exitRate' => (float) ($r['exit_rate'] ?? 0),
                'heatmap' => $this->behaviourLink('heatmap', (string) ($r['path'] ?? '')),
            ], (array) ($d['rows'] ?? []))), 0, 30);
        }
        $out['available'] = $out['kpis'] !== null || $out['funnel'] || $out['events'] || $out['pages'];
        $out['links'] = [
            'overview' => $this->behaviourLink('index'), 'actions' => $this->behaviourLink('actions'),
            'pages' => $this->behaviourLink('pages'), 'journeys' => $this->behaviourLink('journeys'),
        ];

        return $out;
    }

    private function behaviourLink(string $name, ?string $path = null): ?string
    {
        try {
            return route($name === 'index' ? 'seo.behavior' : 'seo.behavior.' . $name,
                array_filter(['siteId' => $this->site->id, 'path' => $path, 'range' => (string) self::DAYS]));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /* ------------------------------------------------------- the last check */

    private function lastCheck(array $ga): array
    {
        $run = SeoRun::where('siteId', $this->site->id)->where('status', SeoRun::DONE)->orderByDesc('id')->first();
        $out = ['at' => null, 'leave' => [], 'pages' => []];
        if (!$run) {
            return $out;
        }
        $out['at'] = $run->finishedAt ? $run->finishedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null;
        $stats = (array) ($run->stats ?: []);
        foreach ((array) ($stats['relations'] ?? []) as $r) {
            $verdict = $r['aiVerdict'] ?? $r['verdict'] ?? null;
            if ($verdict === 'leave' && (int) ($r['clicks'] ?? 0) >= 5) {
                $out['leave'][] = ['query' => (string) ($r['query'] ?? ''), 'page' => (string) ($r['page'] ?? ''), 'clicks' => (int) ($r['clicks'] ?? 0),
                    'engagementRate' => isset($r['engagementRate']) ? (float) $r['engagementRate'] : null,
                    'avgSeconds' => isset($r['avgSeconds']) ? (float) $r['avgSeconds'] : null, 'note' => mb_substr((string) ($r['note'] ?? ''), 0, 300)];
            }
        }
        usort($out['leave'], fn ($a, $b) => $b['clicks'] <=> $a['clicks']);
        $out['leave'] = array_slice($out['leave'], 0, 6);

        // what the check saw on the top landing pages (title, heading, words, load time)
        $paths = array_slice(array_column($ga['landing'] ?? [], 'page'), 0, 10);
        if ($paths) {
            $want = array_flip(array_map(fn ($p) => Analyzer::pathOf($p), $paths));
            SeoPage::where('siteId', $this->site->id)->orderByDesc('id')->limit(400)->get()
                ->each(function ($p) use (&$out, $want) {
                    $path = Analyzer::pathOf((string) $p->url);
                    if (isset($want[$path]) && !isset($out['pages'][$path])) {
                        $out['pages'][$path] = ['title' => mb_substr((string) $p->title, 0, 120), 'h1' => mb_substr((string) $p->h1, 0, 120),
                            'words' => $p->words, 'loadMs' => $p->loadMs, 'status' => $p->httpStatus];
                    }
                });
        }

        return $out;
    }

    /* -------------------------------------------------------------- the rules */

    /** The list without Claude: each rule fires only on what the numbers show. */
    private function rules(array $ga, array $bh, array $check): array
    {
        $items = [];
        $add = function (string $title, string $goal, string $page, string $change, string $why, string $impact, string $effort) use (&$items) {
            $items[] = compact('title', 'goal', 'page', 'change', 'why', 'impact', 'effort') + ['source' => 'rule'];
        };
        $n = fn ($v) => number_format((float) $v);
        $p = fn ($v) => $v === null ? '-' : rtrim(rtrim(number_format($v * 100, 1), '0'), '.') . '%';

        $goals = $ga['goals'] ?? [];
        $goalWord = $goals ? $goals[0]['label'] : 'your goal';
        $goalLower = mb_strtolower($goalWord);
        $t = $ga['totals'] ?? null;
        $pr = $ga['previous'] ?? null;

        // 1. Google Analytics itself
        if ($ga['status'] !== 'ok') {
            $add($ga['status'] === 'error' ? 'Fix the Google Analytics connection' : 'Connect Google Analytics to count your goals',
                'All goals', 'site-wide',
                (string) $ga['message'],
                'Without GA4 this page cannot count sign-ups, leads or sales, or tell which pages and visitors bring them.'
                    . ($ga['source'] === 'saved' ? ' What is shown comes from the totals your last checks saved.' : ''),
                'high', 'small');
        } elseif ((int) ($ga['eventCount'] ?? 0) === 0 && (int) ($t['sessions'] ?? 0) === 0) {
            $add('Check that GA4 is on every page', 'All goals', 'site-wide',
                'GA4 recorded no visits for this site in the last ' . self::DAYS . ' days. Check that the GA4 tag (Google tag or Tag Manager) is on every page and that the property id on this site is the right one.',
                'GA4 sent back 0 visits and 0 events for property ' . $this->site->ga4PropertyId . '.',
                'high', 'small');
        } elseif (!$ga['keyEventsKnown'] || !$goals) {
            $likely = array_column($ga['likelyGoals'] ?? [], 'name');
            $add('Mark your goals as key events in GA4', 'All goals', 'site-wide',
                $likely
                    ? 'In GA4 open Admin > Events and switch on "Mark as key event" for: ' . implode(', ', array_slice($likely, 0, 5)) . '. From the next day this page can tell which pages and visitors bring them.'
                    : 'Send an event to GA4 when someone reaches a goal (for example sign_up when the sign-up form is sent, generate_lead for a contact form, purchase for a sale), then mark it as a key event in GA4 Admin > Events.',
                'GA4 counted ' . $n($ga['eventCount'] ?? 0) . ' events in the last ' . self::DAYS . ' days but none of them is marked as a key event, so nothing here can say what brings ' . ($likely ? 'them' : 'sign-ups, leads or sales') . '.',
                'high', 'small');
        } elseif (!empty($ga['likelyGoals'])) {
            $l = $ga['likelyGoals'][0];
            $add('Also count "' . $l['label'] . '" as a goal', $l['label'], 'site-wide',
                'In GA4 open Admin > Events and switch on "Mark as key event" for ' . $l['name'] . ', so its pages and visitors are measured too.',
                $n($l['count']) . ' times in the last ' . self::DAYS . ' days, not counted as a key event yet.',
                'medium', 'small');
        }

        // 2. key events falling
        if ($t && $pr && $t['keyEvents'] !== null && (int) $pr['keyEvents'] >= 10 && $t['keyEvents'] < $pr['keyEvents'] * 0.8) {
            $fell = collect($goals)->filter(fn ($g) => $g['prevKeyEvents'] >= 5 && $g['keyEvents'] < $g['prevKeyEvents'] * 0.8)->first();
            $add('Find out why ' . ($fell ? mb_strtolower($fell['label']) : 'key events') . ' fell', $fell['label'] ?? $goalWord, 'site-wide',
                'Try the ' . ($fell ? mb_strtolower($fell['label']) : 'sign-up and contact') . ' flow yourself, on a phone and a computer: check every button and form still works and nothing changed on the pages that brought most of them before.',
                $n($t['keyEvents']) . ' key events in the last ' . self::DAYS . ' days against ' . $n($pr['keyEvents']) . ' in the ' . self::DAYS . ' days before'
                    . ($fell ? ' (' . $fell['label'] . ': ' . $n($fell['keyEvents']) . ' against ' . $n($fell['prevKeyEvents']) . ')' : '') . '.',
                'high', 'small');
        }

        // 3. landing pages: many visits, few goals
        $siteRate = $t['rate'] ?? null;
        $used = [];
        if ($siteRate) {
            $weak = array_filter($ga['landing'], fn ($r) => $r['sessions'] >= 30 && $r['rate'] !== null && $r['rate'] < $siteRate * 0.5 && $r['chance'] >= 1);
            foreach (array_slice(array_values($weak), 0, 3) as $r) {
                $used[$r['page']] = true;
                $missed = (int) round($r['chance']);
                $add('Make it easier to reach "' . $goalWord . '" from ' . $r['page'], $goalWord, $r['url'] ?: $r['page'],
                    'Put one clear button or short form for ' . $goalLower . ' near the top of this page and again at the end, and link the page\'s main promise to it. Keep other buttons quieter so this one stands out.',
                    $n($r['sessions']) . ' visits started on this page in the last ' . self::DAYS . ' days and brought ' . $n($r['keyEvents']) . ' key events (' . $p($r['rate']) . '), against ' . $p($siteRate) . ' for the whole site. At the site\'s rate it would bring about ' . $n($missed) . ' more.',
                    $missed >= 10 ? 'high' : ($missed >= 3 ? 'medium' : 'low'), 'medium');
            }
        }

        // 4. entry pages that leak
        $siteEr = $t['engagementRate'] ?? null;
        $leaky = array_filter($ga['landing'], fn ($r) => !isset($used[$r['page']]) && $r['sessions'] >= 30 && $r['engagementRate'] < 0.35);
        usort($leaky, fn ($a, $b) => $b['sessions'] <=> $a['sessions']);
        foreach (array_slice($leaky, 0, 2) as $r) {
            $facts = $check['pages'][Analyzer::pathOf($r['page'])] ?? null;
            $slow = $facts && (int) $facts['loadMs'] >= 3000 ? ' The last check timed it at ' . number_format($facts['loadMs'] / 1000, 1) . ' seconds to load.' : '';
            $add('Keep the visitors who land on ' . $r['page'], $goalWord, $r['url'] ?: $r['page'],
                'Most people leave this page without doing anything. Make the first screen answer what they came for, load fast, and show one next step (' . $goalLower . ', or the most useful page to read next).' . ($slow ? ' Make it load faster first.' : ''),
                $n($r['sessions']) . ' visits started here; only ' . $p($r['engagementRate']) . ' of them stayed and did something' . ($siteEr !== null ? ' (whole site: ' . $p($siteEr) . ')' : '') . ', ' . $n($r['avgSeconds']) . ' seconds on average.' . $slow,
                $r['sessions'] >= 200 ? 'high' : 'medium', 'medium');
        }

        // 5. phones against computers
        $dev = collect($ga['devices'] ?? [])->keyBy(fn ($d) => mb_strtolower($d['name']));
        $m = $dev['mobile'] ?? null;
        $d = $dev['desktop'] ?? null;
        if ($m && $d && $m['sessions'] >= 50 && $d['sessions'] >= 50) {
            $share = $m['sessions'] / max(1, array_sum(array_column($ga['devices'], 'sessions')));
            if ($m['rate'] !== null && $d['rate'] > 0 && $m['rate'] < $d['rate'] * 0.6) {
                $add('Make "' . $goalWord . '" easier on phones', $goalWord, 'site-wide',
                    'Go through ' . $goalLower . ' on a phone: big buttons, as few form fields as possible, nothing covering the form, and the main button visible without scrolling far.',
                    'Phones: ' . $p($m['rate']) . ' of ' . $n($m['sessions']) . ' visits reached a goal; computers: ' . $p($d['rate']) . ' of ' . $n($d['sessions']) . '. Phones are ' . $p($share) . ' of all visits.',
                    $share >= 0.5 ? 'high' : 'medium', 'medium');
            } elseif ($m['engagementRate'] < $d['engagementRate'] - 0.15) {
                $add('Make the site easier to use on phones', $goalWord, 'site-wide',
                    'Open your busiest pages on a phone: text big enough to read, buttons easy to tap, nothing jumping around while it loads, no pop-up covering the page.',
                    'On phones ' . $p($m['engagementRate']) . ' of ' . $n($m['sessions']) . ' visits stayed and did something; on computers ' . $p($d['engagementRate']) . ' of ' . $n($d['sessions']) . '.',
                    $share >= 0.5 ? 'high' : 'medium', 'medium');
            }
        }

        // 6. a channel that brings visits but no goals
        if ($siteRate) {
            $weakCh = collect($ga['channels'] ?? [])->filter(fn ($c) => $c['sessions'] >= 50 && $c['rate'] !== null && $c['rate'] < $siteRate * 0.5)
                ->sortByDesc('sessions')->first();
            if ($weakCh) {
                $how = [
                    'Organic Search' => 'People from Google land on pages that may not lead anywhere: on the pages they land on most (see the table below), add a short next step that fits what they searched.',
                    'Paid Search' => 'Send ads to a page made for the ad, with the sign-up or form on it, instead of the homepage.',
                    'Organic Social' => 'Point social posts to a page with one clear next step, and say in the post what they get by clicking.',
                    'Paid Social' => 'Point social ads to a page made for the ad, with the sign-up or form on it.',
                    'Direct' => 'Make the homepage show the main next step in the first screen.',
                    'Referral' => 'Check which sites send these visitors and give them a page that continues what those sites said.',
                ][$weakCh['name']] ?? 'Look at where these visitors land and give them one clear next step there.';
                $add('Visitors from ' . $weakCh['name'] . ' rarely reach "' . $goalWord . '"', $goalWord, 'site-wide', $how,
                    $weakCh['name'] . ': ' . $p($weakCh['rate']) . ' of ' . $n($weakCh['sessions']) . ' visits reached a goal, against ' . $p($siteRate) . ' for the whole site.',
                    'medium', 'medium');
            }
        }

        // 7. the site's visitor behaviour reports
        if (!empty($bh['available'])) {
            $ev = collect($bh['events'])->keyBy('name');
            foreach ([['sign_up_click', 'sign_up_submit', 'Shorten the sign-up form', 'Sign-ups',
                'Ask only for what is needed to start (an email, or sign in with Google), say what they get for signing up next to the form, and show any mistake next to its field.'],
                ['list_business_click', 'inquiry_submit', 'Make listing a business easier', 'Business inquiries',
                    'Keep the inquiry form short (name, business, contact), say what happens next and how soon, and keep the form on the same page as the button.'],
                ['contact_click', 'contact_submit', 'Make it easier to reach you', 'Messages and calls',
                    'Put the contact form or the phone number where the button is, keep the form to name, contact and message, and say how soon you answer.'],
                ['plan_trip_click', 'trip_created', 'Help more people finish planning a trip', 'Trips created',
                    'Let people make a trip in one step with a sensible start (their place already filled in), and show what they get before asking for anything.']] as [$click, $done, $title, $goal, $change]) {
                $c = (int) ($ev[$click]['n'] ?? 0);
                $s = (int) ($ev[$done]['n'] ?? 0);
                if ($c >= 10 && $s < $c * 0.5) {
                    $add($title, $goal, 'site-wide', $change,
                        self::label($click) . ': ' . $n($c) . ' times in the last ' . self::DAYS . ' days. ' . self::label($done) . ': only ' . $n($s) . ' (' . $p($s / max(1, $c)) . ' of them).',
                        $c >= 50 ? 'high' : 'medium', 'medium');
                }
            }
            // the biggest drop in the trip planner
            $worst = null;
            foreach ($bh['funnel'] as $i => $st) {
                if ($i === 0) {
                    continue;
                }
                $before = $bh['funnel'][$i - 1];
                if ($before['n'] >= 20) {
                    $drop = 1 - $st['n'] / max(1, $before['n']);
                    if ($drop >= 0.5 && (!$worst || $drop > $worst['drop'])) {
                        $worst = ['drop' => $drop, 'from' => $before, 'to' => $st];
                    }
                }
            }
            if ($worst) {
                $add('Help people past "' . $worst['to']['step'] . '" in the trip planner', 'Trips created', 'site-wide',
                    'Make the step after "' . $worst['from']['step'] . '" easier: fewer choices or fields, a clear Next button, and what they picked so far kept in view.',
                    $n($worst['from']['n']) . ' visits reached "' . $worst['from']['step'] . '" and ' . $n($worst['to']['n']) . ' went on to "' . $worst['to']['step'] . '" (' . $p($worst['drop']) . ' gave up there).',
                    $worst['from']['n'] >= 100 ? 'high' : 'medium', 'medium');
            }
            $rage = collect($bh['rage'])->filter(fn ($r) => $r['n'] >= 5)->sortByDesc('n')->first();
            if ($rage) {
                $add('Fix what people keep clicking on ' . $rage['path'], $goalWord, $this->absolute($rage['path']) ?: $rage['path'],
                    ($rage['text'] !== '' ? '"' . $rage['text'] . '"' : 'One spot') . ' on this page gets clicked again and again: make it a working link or button, or make it look less like one; if it is slow, show that it is loading. The heatmap shows where.',
                    $n($rage['n']) . ' rage clicks (3 or more fast clicks on the same spot) in the last ' . self::DAYS . ' days.',
                    $rage['n'] >= 20 ? 'high' : 'medium', 'small');
            }
            $nr = array_filter($bh['noResults'], fn ($r) => $r['n'] >= 3 && $r['label'] !== '');
            if ($nr) {
                $labels = array_map(fn ($r) => '"' . $r['label'] . '"', array_slice(array_values($nr), 0, 4));
                $add('Add what people search for and do not find', 'Searches that end in a visit', 'site-wide',
                    'People searched the site for ' . implode(', ', $labels) . ' and found nothing. Add these places or topics, or send those searches to the closest page.',
                    $n(array_sum(array_column($nr, 'n'))) . ' searches with no results for these words in the last ' . self::DAYS . ' days.',
                    'medium', 'large');
            }
            $shallow = collect($bh['pages'])->filter(fn ($r) => $r['entries'] >= 30 && $r['avgScroll'] > 0 && $r['avgScroll'] < 35)->sortByDesc('entries')->first();
            if ($shallow) {
                $add('Bring the next step higher on ' . $shallow['path'], $goalWord, $this->absolute($shallow['path']) ?: $shallow['path'],
                    'Most visitors stop near the top of this page. Put the main next step (plan a trip, sign up, see the places) in the first screen.',
                    $n($shallow['entries']) . ' visits started here; on average people scrolled ' . round($shallow['avgScroll']) . '% of the page and ' . round($shallow['exitRate']) . '% of views ended the visit here.',
                    $shallow['entries'] >= 150 ? 'high' : 'medium', 'small');
            }
        }

        // 8. searches whose visitors leave (from the last check)
        foreach (array_slice($check['leave'] ?? [], 0, 2) as $r) {
            $add('Give people searching "' . $r['query'] . '" what they came for', $goalWord, $r['page'] ?: 'site-wide',
                'Answer "' . $r['query'] . '" in the first lines of this page and add one next step that fits that search.' . ($r['note'] !== '' ? ' ' . $r['note'] : ''),
                $n($r['clicks']) . ' clicks from Google for "' . $r['query'] . '" in the last check'
                    . ($r['engagementRate'] !== null ? '; ' . $p($r['engagementRate']) . ' of those visits stayed and did something' : '')
                    . ($r['avgSeconds'] !== null ? ', ' . $n($r['avgSeconds']) . ' seconds on average' : '') . '.',
                'medium', 'medium');
        }

        return self::sorted($items);
    }

    /** High impact first; among equals, the smaller job first. */
    public static function sorted(array $items): array
    {
        usort($items, fn ($a, $b) => [self::IMPACT[$a['impact']] ?? 1, self::EFFORT[$a['effort']] ?? 1]
            <=> [self::IMPACT[$b['impact']] ?? 1, self::EFFORT[$b['effort']] ?? 1]);

        return array_slice(array_values($items), 0, self::MAX_ITEMS);
    }

    /** The fingerprint of an idea: the same page and title is one thing to do. */
    public static function fingerprint(?string $url, string $title): string
    {
        return sha1('goal_idea|' . ($url ?? '') . '|' . mb_strtolower(trim($title)));
    }

    /** Each idea with its full URL (null = site-wide), its fingerprint and whether the action plan has it already. */
    public function annotate(array $items, array $inPlan): array
    {
        $in = array_flip($inPlan);

        return array_map(function ($i) use ($in) {
            $i['url'] = $this->absolute($i['page'] ?? null);
            $i['fp'] = self::fingerprint($i['url'], (string) ($i['title'] ?? ''));
            $i['added'] = isset($in[$i['fp']]);

            return $i;
        }, $items);
    }

    /** "/rates" -> "https://site/rates"; a full URL stays; "site-wide" or empty -> null. */
    public function absolute(?string $page): ?string
    {
        $page = trim((string) $page);
        if ($page === '' || mb_strtolower($page) === 'site-wide') {
            return null;
        }
        if (preg_match('#^https?://#i', $page)) {
            return $page;
        }
        if ($page[0] !== '/') {
            return null;
        }

        return rtrim((string) $this->site->url, '/') . $page;
    }

    /* -------------------------------------------------------------- Claude */

    const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'summary' => ['type' => 'string'],
            'items' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string'],
                    'goal' => ['type' => 'string'],
                    'page' => ['type' => 'string'],
                    'change' => ['type' => 'string'],
                    'why' => ['type' => 'string'],
                    'impact' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                    'effort' => ['type' => 'string', 'enum' => ['small', 'medium', 'large']],
                ],
                'required' => ['title', 'goal', 'page', 'change', 'why', 'impact', 'effort'],
                'additionalProperties' => false,
            ]],
        ],
        'required' => ['summary', 'items'],
        'additionalProperties' => false,
    ];

    /** Claude's list from the same numbers (called only when the admin presses the button); kept 12 hours. */
    public function ai(): array
    {
        $ai = new SeoAi($this->settings);
        if (!$ai->ready()) {
            throw new RuntimeException('Add your Claude API key in SEO Manager > Settings first.');
        }
        $data = $this->data();
        $b = $this->site->business();
        $system = 'You help ' . ($b['name'] ?? $this->site->name) . ', a business in the Philippines, get more visitors of its website to reach its goals '
            . '(sign-ups, inquiries, leads, sales, trips planned: the GA4 key events and the site\'s own actions in the data). '
            . 'Write for the owner: plain, simple English, short sentences, no jargon (say "visits", "sign-ups", "people who left", not "sessions", "conversions", "bounce"). '
            . 'Never invent numbers or facts: every number you write must be in the data; when the data is thin, say what to measure first. '
            . 'summary: 2-4 sentences on how visitors reach the goals now, the biggest leak and the biggest chance. '
            . 'items: 4-10 changes, the most valuable first. Each: title (a short instruction), goal (the goal it helps, in words), '
            . 'page (the page path or full URL it is about, or "site-wide"), change (exactly what to change on the page: which button, form, heading or section, where, with suggested words), '
            . 'why (the numbers from the data it is based on), impact (high/medium/low: how many more goals it can bring), effort (small/medium/large). '
            . 'ruleIdeas are what simple rules found: keep the good ones, improve them, drop weak ones, add what they missed.';
        $user = json_encode([
            'site' => ['name' => $this->site->name, 'url' => $this->site->url, 'business' => $b['name'] ?? null],
            'period' => $data['range'],
            'googleAnalytics' => $this->forAi($data['ga']),
            'siteBehaviour' => !empty($data['behaviour']['available']) ? array_diff_key($data['behaviour'], array_flip(['links', 'errors', 'applies', 'available'])) : null,
            'lastCheck' => $data['lastCheck'],
            'ruleIdeas' => array_map(fn ($i) => array_diff_key($i, ['source' => 1]), $data['rules']),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $res = $ai->json($system, $user, self::SCHEMA, 16000);
        $items = [];
        foreach ((array) ($res['items'] ?? []) as $i) {
            $title = trim((string) ($i['title'] ?? ''));
            $change = trim((string) ($i['change'] ?? ''));
            if ($title === '' || $change === '') {
                continue;
            }
            $page = trim((string) ($i['page'] ?? ''));
            $items[] = [
                'title' => mb_substr($title, 0, 200),
                'goal' => mb_substr(trim((string) ($i['goal'] ?? '')) ?: 'Goals', 0, 100),
                'page' => $page === '' ? 'site-wide' : mb_substr($page, 0, 500),
                'change' => mb_substr($change, 0, 2000),
                'why' => mb_substr(trim((string) ($i['why'] ?? '')), 0, 1500),
                'impact' => isset(self::IMPACT[$i['impact'] ?? '']) ? $i['impact'] : 'medium',
                'effort' => isset(self::EFFORT[$i['effort'] ?? '']) ? $i['effort'] : 'medium',
                'source' => 'ai',
            ];
        }
        if (!$items) {
            throw new RuntimeException('Claude sent back no changes. Try Write it again.');
        }
        $out = [
            'summary' => mb_substr(trim((string) ($res['summary'] ?? '')), 0, 2000),
            'items' => self::sorted($items),
            'by' => trim(($ai->source() ? $ai->source() . ' key · ' : '') . $ai->model()),
            'at' => Carbon::now('Asia/Manila')->format('Y-m-d H:i'),
        ];
        Cache::put(self::aiKey($this->site->id), $out, self::AI_TTL);

        return $out;
    }

    /** The GA4 part, short: no daily rows (Claude gets the totals and the two periods). */
    private function forAi(array $ga): array
    {
        $round = fn ($rows, $n) => array_slice($rows, 0, $n);

        return [
            'status' => $ga['status'], 'note' => $ga['message'], 'from' => $ga['source'],
            'keyEventsMeasured' => $ga['keyEventsKnown'],
            'last28Days' => $ga['totals'], 'previous28Days' => $ga['previous'],
            'goals' => $ga['goals'], 'goalLikeEventsNotMarked' => $ga['likelyGoals'],
            'landingPagesBiggestChanceFirst' => $round($ga['landing'], 15),
            'chanceMeans' => $ga['chance'] === 'keyEvents' ? 'key events missed against the whole site\'s rate' : 'visits that left without doing anything',
            'channels' => $ga['channels'], 'devices' => $ga['devices'],
        ];
    }
}
