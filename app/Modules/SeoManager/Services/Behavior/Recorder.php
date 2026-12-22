<?php

namespace App\Modules\SeoManager\Services\Behavior;

use App\Modules\SeoManager\Models\SeoSite;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Stores what public/seo-app/dsbh.js sends to /api/seo-bh/v1/c for one site (ported from
 * TouristGuide.ph's App\Services\BehaviorRecorder). One message per page view at load (with the
 * view's details in "i"), then every few engaged seconds and when the page is hidden: the totals so
 * far (engaged seconds, deepest scroll, the sections read) and the clicks and actions since the last.
 *
 *   { s: visit id, v: visitor id, n: new visitor 0|1, p: page view id,
 *     i: { u: path, t: title, k: page type, r: referrer, l: language, sw: screen width,
 *          q: { utm_source, utm_medium, utm_campaign }, g: gclid 0|1, f: fbclid 0|1, lt: load ms },
 *     e: engaged s, d: scroll %, h: page height, w: viewport width, vh: viewport height,
 *     a: [[section, seconds, reached 0|1], ...],
 *     c: [[x, y, element path, rx, ry, tag, text, href, rage 0|1], ...],
 *     x: [[action, label, value], ...] }
 *
 * Totals only grow (a late or repeated message never lowers them); the visit's views and engaged time
 * are recounted from its page views on every message. Every row has the site's id, and a visit or a
 * page view of another site is never touched. Times are UTC. No IP address, no cookie: the ids are
 * random ones the browser keeps.
 */
class Recorder
{
    private const MAX_CLICKS = 40;
    private const MAX_EVENTS = 30;
    private const MAX_SECTIONS = 40;

    public function record(SeoSite $site, array $d, Request $req): bool
    {
        $siteId = (int) $site->id;
        $sid = $this->id($d['s'] ?? null);
        $vid = $this->id($d['v'] ?? null);
        $pid = $this->id($d['p'] ?? null);
        if (!$sid || !$vid || !$pid) {
            return false;
        }
        $info = is_array($d['i'] ?? null) ? $d['i'] : null;
        $now = Carbon::now('UTC')->toDateTimeString();

        $visit = DB::table('seo_bh_visits')->where('siteId', $siteId)->where('sid', $sid)->first();
        if (!$visit) {
            if (!$info) {
                return false;
            }
            DB::table('seo_bh_visits')->insertOrIgnore($this->visitRow($site, $sid, $vid, (bool) ($d['n'] ?? false), $info, $req) + ['startedAt' => $now, 'lastAt' => $now]);
            $visit = DB::table('seo_bh_visits')->where('siteId', $siteId)->where('sid', $sid)->first();
            if (!$visit) {
                return false;
            }
        }

        $view = DB::table('seo_bh_views')->where('siteId', $siteId)->where('pid', $pid)->first();
        if (!$view) {
            if (!$info) {
                return false;
            }
            $prev = DB::table('seo_bh_views')->where('visitId', $visit->id)->orderByDesc('id')->first(['path', 'seq']);
            $vw = $this->int($d['w'] ?? null, 0, 10000);
            DB::table('seo_bh_views')->insertOrIgnore([
                'siteId' => $siteId,
                'visitId' => $visit->id,
                'pid' => $pid,
                'seq' => min(65000, (int) ($prev->seq ?? 0) + 1),
                'path' => Parse::path((string) ($info['u'] ?? '/')),
                'pageType' => Parse::pageType($info['k'] ?? null),
                'title' => $this->text($info['t'] ?? null, 200),
                'prevPath' => $prev->path ?? null,
                'created_at' => $now,
                'updated_at' => $now,
                'vw' => $vw ?: null,
                'vh' => $this->int($d['vh'] ?? null, 0, 10000) ?: null,
                'device' => Parse::widthBucket($vw),
                'loadMs' => $this->int($info['lt'] ?? null, 0, 120000) ?: null,
            ]);
            $view = DB::table('seo_bh_views')->where('siteId', $siteId)->where('pid', $pid)->first();
            if (!$view) {
                return false;
            }
        }
        if ((int) $view->visitId !== (int) $visit->id) {
            return false;
        }

        $upd = ['updated_at' => $now];
        $eng = $this->int($d['e'] ?? 0, 0, 3600);
        if ($eng > (int) $view->engagedS) {
            $upd['engagedS'] = $eng;
        }
        $scroll = $this->int($d['d'] ?? 0, 0, 100);
        if ($scroll > (int) $view->scrollPct) {
            $upd['scrollPct'] = $scroll;
        }
        if ($h = $this->int($d['h'] ?? null, 0, 200000)) {
            $upd['docH'] = $h;
        }
        if (!$view->vw && ($w = $this->int($d['w'] ?? null, 0, 10000))) {
            $upd['vw'] = $w;
            $upd['device'] = Parse::widthBucket($w);
        }
        if (is_array($d['a'] ?? null) && ($sections = $this->sections($d['a']))) {
            $upd['sections'] = json_encode($sections, JSON_UNESCAPED_UNICODE);
        }

        $clicks = $this->clicks(is_array($d['c'] ?? null) ? $d['c'] : [], $siteId, $view, $d, $now);
        if ($clicks) {
            DB::table('seo_bh_clicks')->insert($clicks);
            $upd['clicks'] = min(65000, (int) $view->clicks + count($clicks));
        }
        DB::table('seo_bh_views')->where('id', $view->id)->update($upd);

        $events = $this->events(is_array($d['x'] ?? null) ? $d['x'] : [], $siteId, (int) $visit->id, $view, $now);
        if ($events) {
            DB::table('seo_bh_events')->insert($events);
        }

        $id = (int) $visit->id;
        $totals = DB::table('seo_bh_views')->where('visitId', $id)->selectRaw('count(*) n, coalesce(sum(engagedS), 0) s')->first();
        DB::table('seo_bh_visits')->where('id', $id)->update([
            'lastAt' => $now,
            'views' => min(65000, (int) ($totals->n ?? 0)),
            'engagedS' => (int) ($totals->s ?? 0),
            'events' => min(65000, (int) $visit->events + count($events)),
        ]);

        return true;
    }

    private function visitRow(SeoSite $site, string $sid, string $vid, bool $isNew, array $info, Request $req): array
    {
        $ua = (string) $req->userAgent();
        $ref = (string) ($info['r'] ?? '');
        $refHost = $ref !== '' ? (parse_url($ref, PHP_URL_HOST) ?: null) : null;
        $utm = [];
        foreach (['utm_source' => 80, 'utm_medium' => 80, 'utm_campaign' => 120] as $k => $len) {
            $v = is_array($info['q'] ?? null) ? ($info['q'][$k] ?? null) : null;
            $utm[$k] = $this->text($v, $len);
        }
        [$source, $sourceName] = Parse::source($refHost, (string) $site->host, $utm, !empty($info['g']), !empty($info['f']));
        // the country the hosting edge (Cloudflare) saw; never the address itself
        $country = strtoupper((string) $req->header('CF-IPCountry', ''));
        $sw = $this->int($info['sw'] ?? null, 0, 20000);

        return [
            'siteId' => (int) $site->id,
            'sid' => $sid,
            'vid' => $vid,
            'isNew' => $isNew,
            'landingPath' => Parse::path((string) ($info['u'] ?? '/')),
            'referrerHost' => $refHost ? substr(strtolower($refHost), 0, 120) : null,
            'source' => $source,
            'sourceName' => $sourceName ? substr($sourceName, 0, 60) : null,
            'utmSource' => $utm['utm_source'],
            'utmMedium' => $utm['utm_medium'],
            'utmCampaign' => $utm['utm_campaign'],
            'device' => Parse::device($ua, $sw ?: null),
            'os' => Parse::os($ua),
            'browser' => Parse::browser($ua),
            'country' => preg_match('~^[A-Z]{2}$~', $country) && !in_array($country, ['XX', 'T1'], true) ? $country : null,
            'lang' => $this->text($info['l'] ?? null, 8, '~^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,4})?$~'),
            'screenW' => $sw ?: null,
            'member' => false,
        ];
    }

    private function sections(array $list): array
    {
        $out = [];
        foreach (array_slice($list, 0, self::MAX_SECTIONS) as $s) {
            if (!is_array($s)) {
                continue;
            }
            $label = $this->text($s[0] ?? null, 80);
            if ($label === null) {
                continue;
            }
            $out[] = [$label, $this->int($s[1] ?? 0, 0, 3600), !empty($s[2]) ? 1 : 0];
        }

        return $out;
    }

    private function clicks(array $list, int $siteId, object $view, array $d, string $now): array
    {
        $vw = $this->int($d['w'] ?? null, 0, 10000) ?: (int) ($view->vw ?? 0);
        $docH = $this->int($d['h'] ?? null, 0, 200000) ?: (int) ($view->docH ?? 0);
        if (!$vw) {
            return [];
        }
        $out = [];
        foreach (array_slice($list, 0, self::MAX_CLICKS) as $c) {
            if (!is_array($c) || !isset($c[0], $c[1])) {
                continue;
            }
            $sel = $this->text($c[2] ?? null, 255, '~^(body|#[A-Za-z][\w-]*)(>[A-Za-z][A-Za-z0-9-]*(\.\d+)?)*$~');
            $out[] = [
                'siteId' => $siteId,
                'viewId' => $view->id,
                'path' => $view->path,
                'device' => Parse::widthBucket($vw),
                'created_at' => $now,
                'x' => $this->int($c[0], 0, 20000),
                'y' => $this->int($c[1], 0, 200000),
                'vw' => $vw,
                'docH' => max($docH, 1),
                'sel' => $sel,
                'rx' => $sel ? $this->int($c[3] ?? 500, 0, 1000) : null,
                'ry' => $sel ? $this->int($c[4] ?? 500, 0, 1000) : null,
                'tag' => $this->text($c[5] ?? null, 12, '~^[a-z][a-z0-9-]*$~'),
                'text' => $this->text($c[6] ?? null, 80),
                'href' => $this->text($c[7] ?? null, 255),
                'rage' => !empty($c[8]),
            ];
        }

        return $out;
    }

    private function events(array $list, int $siteId, int $visitId, object $view, string $now): array
    {
        $out = [];
        foreach (array_slice($list, 0, self::MAX_EVENTS) as $e) {
            if (!is_array($e)) {
                continue;
            }
            $name = $this->text($e[0] ?? null, 40, '~^[a-z][a-z0-9_]{1,39}$~');
            if (!$name) {
                continue;
            }
            $value = $e[2] ?? null;
            $out[] = [
                'siteId' => $siteId,
                'visitId' => $visitId,
                'viewId' => $view->id,
                'path' => $view->path,
                'name' => $name,
                'label' => $this->text($e[1] ?? null, 160),
                'value' => is_numeric($value) ? max(-2000000000, min(2000000000, (int) $value)) : null,
                'created_at' => $now,
            ];
        }

        return $out;
    }

    private function id($v): ?string
    {
        return is_string($v) && preg_match('~^[a-z0-9]{8,24}$~', $v) ? $v : null;
    }

    private function int($v, int $min, int $max): int
    {
        return is_numeric($v) ? max($min, min($max, (int) round((float) $v))) : $min;
    }

    /** Trimmed single-line text, cut to $len, or null when empty or not matching $re. */
    private function text($v, int $len, ?string $re = null): ?string
    {
        if (!is_scalar($v)) {
            return null;
        }
        $v = trim(preg_replace('~\s+~u', ' ', strip_tags((string) $v)) ?? '');
        if ($v === '') {
            return null;
        }
        $v = mb_substr($v, 0, $len);

        return $re === null || preg_match($re, $v) ? $v : null;
    }
}
