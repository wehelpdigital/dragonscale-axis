<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Behavior\SiteBehavior;
use App\Modules\SeoManager\Services\Google;
use App\Support\RgInsights;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * SEO Manager > Visitor behavior (2026-12-23; was TouristGuidePh > Visitor Behavior): how people use
 * each of the admin's websites. Tabs: overview, pages (and one page), heatmaps, journeys, visits (and
 * one visit), actions, live, Search Console, tracking setup. ?siteId= picks the website (only the
 * admin's own; default TouristGuide.ph, else the first). The numbers come from
 * Services\Behavior\SiteBehavior: TouristGuide.ph's own recording (App\Support\RgInsights, with
 * its Local / Live switch off production), every other site's dsbh.js snippet. Search Console
 * through SEO Manager's own Google connection (Settings), for any site.
 */
class BehaviorController extends SeoController
{
    /** tab => route name */
    public const TABS = [
        'overview' => 'seo.behavior', 'pages' => 'seo.behavior.pages', 'heatmap' => 'seo.behavior.heatmap',
        'journeys' => 'seo.behavior.journeys', 'visits' => 'seo.behavior.visits', 'actions' => 'seo.behavior.actions',
        'live' => 'seo.behavior.live', 'search' => 'seo.behavior.search', 'setup' => 'seo.behavior.setup',
    ];

    /** The admin's site the page is about: ?siteId= when it is theirs, else TouristGuide.ph, else the first. */
    private function pick(Request $r, $sites): ?SeoSite
    {
        $id = (int) $r->query('siteId', $r->input('siteId', 0));
        $site = $id > 0 ? $sites->firstWhere('id', $id) : null;

        return $site ?: ($sites->first(fn ($s) => SiteBehavior::isTouristGuide($s)) ?: $sites->first());
    }

    /** Range presets and dates as strings only (a crafted ?range[]= must not break a page). */
    private static function rangeQuery(Request $r): array
    {
        return array_filter(['range' => $r->query('range'), 'from' => $r->query('from'), 'to' => $r->query('to')], fn ($v) => is_string($v) && $v !== '');
    }

    private static function range(Request $r): array
    {
        $clean = Request::create('/', 'GET', self::rangeQuery($r));

        return RgInsights::range($clean);
    }

    private function dates(Request $r): array
    {
        $rg = self::range($r);

        return ['from' => $rg['from'], 'to' => $rg['to']];
    }

    /** Strings from the query only. */
    private static function only(Request $r, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $v = $r->query($k);
            if (is_string($v) && $v !== '') {
                $out[$k] = mb_substr($v, 0, 255);
            }
        }

        return $out;
    }

    /** Opens a tab: the site, or the "add a website first" page. */
    private function open(Request $r, string $name, callable $data)
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }
        $sites = $this->sites();
        $site = $this->pick($r, $sites);
        if (!$site) {
            return view('seo::behavior.none');
        }
        $isTg = SiteBehavior::isTouristGuide($site);
        $keep = ['siteId' => $site->id] + self::rangeQuery($r);

        return view('seo::behavior.' . $name, $data($site, $isTg) + [
            'rg' => self::range($r),
            'site' => $site,
            'groups' => SiteBehavior::grouped($sites),
            'isTg' => $isTg,
            'source' => $isTg ? RgInsights::source() : 'default',
            'siteUrl' => $isTg ? RgInsights::url() : rtrim((string) $site->url, '/'),
            'canSwitch' => $isTg && RgInsights::canSwitch(),
            'keep' => $keep,
            'seenAt' => $isTg ? null : SiteBehavior::seenAt($site),
        ]);
    }

    public function overview(Request $r)
    {
        return $this->open($r, 'overview', fn ($site) => ['tab' => 'overview', 'res' => SiteBehavior::get($site, 'overview', $this->dates($r))]);
    }

    public function pages(Request $r)
    {
        return $this->open($r, 'pages', fn ($site) => ['tab' => 'pages',
            'res' => SiteBehavior::get($site, 'pages', $this->dates($r) + self::only($r, ['sort', 'dir', 'type', 'q', 'page', 'min']) + ['per' => 50])]);
    }

    public function page(Request $r)
    {
        $path = '/' . ltrim((string) (is_string($r->query('path')) ? $r->query('path') : '/'), '/');

        return $this->open($r, 'page', function ($site) use ($r, $path) {
            $gsc = null;
            if ($g = $this->google()) {
                try {
                    if ($prop = $this->gscProperty($g, $site)) {
                        $d = $this->gscDates($r);
                        $base = str_starts_with($prop, 'sc-domain:') ? rtrim((string) $site->url, '/') : rtrim($prop, '/');
                        $url = $base . ($path === '/' ? '/' : $path);
                        $gsc = ['rows' => $this->gscRows($g, $prop, $d['from'], $d['to'], ['query'], 25, [['dimension' => 'page', 'operator' => 'equals', 'expression' => $url]]), 'url' => $url];
                    }
                } catch (\Throwable $e) {
                    $gsc = ['error' => $e->getMessage()];
                }
            }

            return ['tab' => 'pages', 'res' => SiteBehavior::get($site, 'page', $this->dates($r) + ['path' => $path]), 'path' => $path, 'gsc' => $gsc];
        });
    }

    public function heatmap(Request $r)
    {
        return $this->open($r, 'heatmap', function ($site) use ($r) {
            $path = '/' . ltrim((string) (is_string($r->query('path')) ? $r->query('path') : ''), '/');
            $paths = SiteBehavior::get($site, 'paths', $this->dates($r));
            if ($path === '/' && !$r->has('path') && ($paths['ok'] ?? false) && !empty($paths['data']['rows'][0]['path'])) {
                $path = $paths['data']['rows'][0]['path'];
            }
            $device = in_array($r->query('device'), ['desktop', 'tablet', 'mobile'], true) ? $r->query('device') : 'desktop';
            $mode = in_array($r->query('mode'), ['clicks', 'scroll', 'attention'], true) ? $r->query('mode') : 'clicks';

            return ['tab' => 'heatmap', 'paths' => $paths, 'path' => $path, 'device' => $device, 'mode' => $mode];
        });
    }

    /** JSON for the heatmap frame (the browser posts it into the page). Only the admin's own site. */
    public function heatmapData(Request $r)
    {
        $site = $this->site($r->query('siteId'));
        if (!$site) {
            return response()->json(['ok' => false, 'error' => 'Website not found.'], 404);
        }
        $res = SiteBehavior::get($site, 'heatmap', $this->dates($r) + ['path' => (string) (is_string($r->query('path')) ? $r->query('path') : '/'),
            'device' => (string) (is_string($r->query('device')) ? $r->query('device') : 'desktop')], 120);

        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    public function journeys(Request $r)
    {
        return $this->open($r, 'journeys', fn ($site) => ['tab' => 'journeys', 'res' => SiteBehavior::get($site, 'flows', $this->dates($r))]);
    }

    public function visits(Request $r)
    {
        return $this->open($r, 'visits', fn ($site) => ['tab' => 'visits',
            'res' => SiteBehavior::get($site, 'sessions', $this->dates($r) + self::only($r, ['page', 'source', 'device', 'country', 'path', 'event', 'returning', 'min_views']), 30)]);
    }

    public function visit(Request $r)
    {
        return $this->open($r, 'visit', fn ($site) => ['tab' => 'visits', 'res' => SiteBehavior::get($site, 'session', ['id' => (int) $r->query('id')], 30)]);
    }

    public function actions(Request $r)
    {
        return $this->open($r, 'actions', fn ($site) => ['tab' => 'actions', 'res' => SiteBehavior::get($site, 'events', $this->dates($r))]);
    }

    public function live(Request $r)
    {
        return $this->open($r, 'live', fn ($site) => ['tab' => 'live', 'res' => SiteBehavior::get($site, 'live', [], 0)]);
    }

    public function liveData(Request $r)
    {
        $site = $this->site($r->query('siteId'));
        if (!$site) {
            return response()->json(['ok' => false, 'error' => 'Website not found.'], 404);
        }
        $res = SiteBehavior::get($site, 'live', [], 0);

        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    public function search(Request $r)
    {
        return $this->open($r, 'search', function ($site) use ($r) {
            $g = $this->google();
            $data = ['tab' => 'search', 'configured' => (bool) $g, 'email' => $g ? $g->email() : null];
            if (!$g) {
                return $data;
            }
            try {
                $prop = $this->gscProperty($g, $site);
                $data['property'] = $prop;
                $data['gscSites'] = Cache::remember('seo_bh_gscsites:' . md5($g->email()), 600, fn () => $g->gscSites());
                if ($prop) {
                    $d = $this->gscDates($r);
                    $days = (int) round(abs(Carbon::parse($d['from'])->diffInDays(Carbon::parse($d['to'])))) + 1;
                    $pTo = Carbon::parse($d['from'])->subDay();
                    $pFrom = $pTo->copy()->subDays($days - 1);
                    $data['gscRange'] = $d;
                    $data['totals'] = $this->gscRows($g, $prop, $d['from'], $d['to'], [], 1)[0] ?? null;
                    $data['prevTotals'] = $this->gscRows($g, $prop, $pFrom->toDateString(), $pTo->toDateString(), [], 1)[0] ?? null;
                    $data['days'] = $this->gscRows($g, $prop, $d['from'], $d['to'], ['date'], 500);
                    $data['queries'] = $this->gscRows($g, $prop, $d['from'], $d['to'], ['query'], 250);
                    $data['pagesRows'] = $this->gscRows($g, $prop, $d['from'], $d['to'], ['page'], 100);
                    $data['devices'] = $this->gscRows($g, $prop, $d['from'], $d['to'], ['device'], 10);
                    $data['countries'] = $this->gscRows($g, $prop, $d['from'], $d['to'], ['country'], 12);
                }
            } catch (\Throwable $e) {
                $data['error'] = $e->getMessage();
            }

            return $data;
        });
    }

    public function setup(Request $r)
    {
        return $this->open($r, 'setup', function ($site, $isTg) {
            $g = $this->google();
            $data = ['tab' => 'setup', 'gscConfigured' => (bool) $g, 'gscEmail' => $g ? $g->email() : null];
            if ($isTg) {
                return $data + ['status' => RgInsights::get('status', [], 0), 'keySet' => RgInsights::key() !== ''];
            }

            return $data + [
                'status' => SiteBehavior::get($site, 'status', [], 0),
                'snippet' => SiteBehavior::snippet($site),
                'recording' => SiteBehavior::recording($site),
            ];
        });
    }

    /** Off production, TouristGuide.ph only: read the local site or the live one. */
    public function source(Request $r)
    {
        if (RgInsights::canSwitch()) {
            session(['rg_insights_src' => $r->input('src') === 'live' ? 'live' : 'local']);
        }

        return back();
    }

    /**
     * The old TouristGuidePh > Visitor Behavior addresses (/resort-guru-behavior*, routes/web.php): the same
     * tab here, with the query kept and the admin's TouristGuide.ph site picked. 302, never a 301 browsers keep.
     */
    public function fromTouristGuide(Request $r)
    {
        $rest = substr(trim($r->path(), '/'), strlen('resort-guru-behavior'));
        $to = '/seo-behavior' . (preg_match('~^-[a-z-]+$~', $rest) ? $rest : '');
        $q = $r->query();
        $tg = $this->installed() ? $this->sites()->first(fn ($s) => SiteBehavior::isTouristGuide($s)) : null;
        if ($tg) {
            $q['siteId'] = $tg->id;
        }

        return redirect(url($to) . ($q ? '?' . http_build_query($q) : ''), 302);
    }

    // ------------------------------------------------------------------ Search Console (SEO Manager's Google connection)

    private function google(): ?Google
    {
        try {
            return Google::for(SeoSetting::for($this->uid()));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** The site's property (the one typed in on the site, else found), kept 10 minutes. */
    private function gscProperty(Google $g, SeoSite $site): ?string
    {
        if (trim((string) $site->gscProperty) !== '') {
            return trim((string) $site->gscProperty);
        }
        $p = Cache::remember('seo_bh_gscprop:' . $site->id . ':' . md5($g->email()), 600, fn () => (string) $g->gscProperty($site));

        return $p !== '' ? $p : null;
    }

    /** Search Console rows in the shape the tabs draw: ['keys' => [...], clicks, impressions, ctr, position]; kept 3 hours. */
    private function gscRows(Google $g, string $prop, string $from, string $to, array $dims, int $limit, array $filters = []): array
    {
        $key = 'seo_bh_gsc:' . md5($g->email() . '|' . $prop . '|' . json_encode([$from, $to, $dims, $limit, $filters]));

        return Cache::remember($key, 3 * 3600, fn () => array_map(fn ($row) => [
            'keys' => array_map(fn ($d) => (string) ($row[$d] ?? ''), $dims),
            'clicks' => $row['clicks'] ?? 0, 'impressions' => $row['impressions'] ?? 0, 'ctr' => $row['ctr'] ?? 0, 'position' => $row['position'] ?? 0,
        ], $g->gscQuery($prop, $from, $to, $dims, $limit, $filters)));
    }

    /** Search Console keeps the last two or three days incomplete: its range ends two days back. */
    private function gscDates(Request $r): array
    {
        $rg = self::range($r);
        $end = now('Asia/Manila')->subDays(2)->toDateString();
        $to = min($rg['to'], $end);
        $from = min($rg['from'], $to);

        return ['from' => $from, 'to' => $to];
    }
}
