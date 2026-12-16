<?php

namespace App\Http\Controllers\resortGuruAdmin;

use App\Http\Controllers\Controller;
use App\Support\GoogleSearchConsole;
use App\Support\RgInsights;
use Illuminate\Http\Request;

/**
 * TouristGuidePh > Visitor Behavior: how people use the public site, from the site's own first-party
 * recording (App\Support\Behavior on the site, read through App\Support\RgInsights), plus Google
 * Search Console data (App\Support\GoogleSearchConsole). Tabs: overview, pages, heatmaps, journeys,
 * visits, actions, Search Console, setup.
 */
class RgBehaviorController extends Controller
{
    private function view(string $name, Request $r, array $data = [])
    {
        $rg = RgInsights::range($r);
        return view('resortGuruAdmin.behavior.' . $name, $data + [
            'rg' => $rg,
            'source' => RgInsights::source(),
            'siteUrl' => RgInsights::url(),
            'canSwitch' => RgInsights::canSwitch(),
        ]);
    }

    private function dates(Request $r): array
    {
        $rg = RgInsights::range($r);
        return ['from' => $rg['from'], 'to' => $rg['to']];
    }

    public function overview(Request $r)
    {
        return $this->view('overview', $r, ['tab' => 'overview', 'res' => RgInsights::get('overview', $this->dates($r))]);
    }

    public function pages(Request $r)
    {
        $params = $this->dates($r) + $r->only(['sort', 'dir', 'type', 'q', 'page', 'min']) + ['per' => 50];
        return $this->view('pages', $r, ['tab' => 'pages', 'res' => RgInsights::get('pages', $params)]);
    }

    public function page(Request $r)
    {
        $path = '/' . ltrim((string) $r->query('path', '/'), '/');
        $res = RgInsights::get('page', $this->dates($r) + ['path' => $path]);
        $gsc = null;
        if (GoogleSearchConsole::configured()) {
            try {
                $host = (string) parse_url(RgInsights::url(), PHP_URL_HOST);
                if ($prop = GoogleSearchConsole::property($host)) {
                    $rg = $this->gscDates($r);
                    $url = (str_starts_with($prop, 'sc-domain:') ? 'https://' . substr($prop, 10) : rtrim($prop, '/')) . ($path === '/' ? '/' : $path);
                    $gsc = ['rows' => GoogleSearchConsole::query($prop, $rg['from'], $rg['to'], ['query'], 25, [['dimension' => 'page', 'operator' => 'equals', 'expression' => $url]]), 'url' => $url];
                }
            } catch (\Throwable $e) {
                $gsc = ['error' => $e->getMessage()];
            }
        }
        return $this->view('page', $r, ['tab' => 'pages', 'res' => $res, 'path' => $path, 'gsc' => $gsc]);
    }

    public function heatmap(Request $r)
    {
        $path = '/' . ltrim((string) $r->query('path', ''), '/');
        $paths = RgInsights::get('paths', $this->dates($r));
        if ($path === '/' && !$r->has('path') && ($paths['ok'] ?? false) && !empty($paths['data']['rows'][0]['path'])) {
            $path = $paths['data']['rows'][0]['path'];
        }
        $device = in_array($r->query('device'), ['desktop', 'tablet', 'mobile'], true) ? $r->query('device') : 'desktop';
        $mode = in_array($r->query('mode'), ['clicks', 'scroll', 'attention'], true) ? $r->query('mode') : 'clicks';
        return $this->view('heatmap', $r, ['tab' => 'heatmap', 'paths' => $paths, 'path' => $path, 'device' => $device, 'mode' => $mode]);
    }

    /** JSON for the heatmap frame (the browser posts it into the page). */
    public function heatmapData(Request $r)
    {
        $res = RgInsights::get('heatmap', $this->dates($r) + ['path' => (string) $r->query('path', '/'), 'device' => (string) $r->query('device', 'desktop')], 120);
        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    public function journeys(Request $r)
    {
        return $this->view('journeys', $r, ['tab' => 'journeys', 'res' => RgInsights::get('flows', $this->dates($r))]);
    }

    public function visits(Request $r)
    {
        $params = $this->dates($r) + $r->only(['page', 'source', 'device', 'country', 'path', 'event', 'returning', 'min_views']);
        return $this->view('visits', $r, ['tab' => 'visits', 'res' => RgInsights::get('sessions', $params, 30)]);
    }

    public function visit(Request $r)
    {
        return $this->view('visit', $r, ['tab' => 'visits', 'res' => RgInsights::get('session', ['id' => (int) $r->query('id')], 30)]);
    }

    public function actions(Request $r)
    {
        return $this->view('actions', $r, ['tab' => 'actions', 'res' => RgInsights::get('events', $this->dates($r))]);
    }

    public function live(Request $r)
    {
        return $this->view('live', $r, ['tab' => 'live', 'res' => RgInsights::get('live', [], 0)]);
    }

    public function liveData()
    {
        $res = RgInsights::get('live', [], 0);
        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    /** Search Console keeps the last two or three days incomplete: its range ends two days back. */
    private function gscDates(Request $r): array
    {
        $rg = RgInsights::range($r);
        $end = now('Asia/Manila')->subDays(2)->toDateString();
        $to = min($rg['to'], $end);
        $from = min($rg['from'], $to);
        return ['from' => $from, 'to' => $to];
    }

    public function search(Request $r)
    {
        $data = ['tab' => 'search', 'configured' => GoogleSearchConsole::configured(), 'email' => GoogleSearchConsole::clientEmail()];
        if ($data['configured']) {
            try {
                $host = (string) parse_url(RgInsights::url(), PHP_URL_HOST);
                $prop = GoogleSearchConsole::property($host);
                $data['property'] = $prop;
                $data['sites'] = GoogleSearchConsole::sites();
                if ($prop) {
                    $d = $this->gscDates($r);
                    $days = (int) round(abs(\Carbon\Carbon::parse($d['from'])->diffInDays(\Carbon\Carbon::parse($d['to'])))) + 1;
                    $pTo = \Carbon\Carbon::parse($d['from'])->subDay();
                    $pFrom = $pTo->copy()->subDays($days - 1);
                    $data['gscRange'] = $d;
                    $data['totals'] = GoogleSearchConsole::query($prop, $d['from'], $d['to'], [], 1)[0] ?? null;
                    $data['prevTotals'] = GoogleSearchConsole::query($prop, $pFrom->toDateString(), $pTo->toDateString(), [], 1)[0] ?? null;
                    $data['days'] = GoogleSearchConsole::query($prop, $d['from'], $d['to'], ['date'], 500);
                    $data['queries'] = GoogleSearchConsole::query($prop, $d['from'], $d['to'], ['query'], 250);
                    $data['pagesRows'] = GoogleSearchConsole::query($prop, $d['from'], $d['to'], ['page'], 100);
                    $data['devices'] = GoogleSearchConsole::query($prop, $d['from'], $d['to'], ['device'], 10);
                    $data['countries'] = GoogleSearchConsole::query($prop, $d['from'], $d['to'], ['country'], 12);
                }
            } catch (\Throwable $e) {
                $data['error'] = $e->getMessage();
            }
        }
        return $this->view('search', $r, $data);
    }

    public function setup(Request $r)
    {
        return $this->view('setup', $r, [
            'tab' => 'setup',
            'status' => RgInsights::get('status', [], 0),
            'gscConfigured' => GoogleSearchConsole::configured(),
            'gscEmail' => GoogleSearchConsole::clientEmail(),
            'keySet' => RgInsights::key() !== '',
        ]);
    }

    /** Off production: read the local site or the live one. */
    public function source(Request $r)
    {
        if (RgInsights::canSwitch()) session(['rg_insights_src' => $r->input('src') === 'live' ? 'live' : 'local']);
        return back();
    }
}
