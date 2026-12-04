<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioSetting;
use App\Models\StudioShortLink;
use App\Services\Studio\StudioLinks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Tracked short links (2026-12-04).
 *
 *   go()        GET /go?c=CODE, no login and no session: counts the click and
 *               sends the person on (302). Facebook's link-preview crawler
 *               fetches every link when a post goes out: it is logged as a bot,
 *               not counted, and redirected too, so the preview shows the
 *               destination's own title and picture.
 *   settings()  Studio > Settings > Links (shorten links, UTM codes, the short address)
 *   data()      Studio > Results > Link clicks
 */
class StudioLinkController extends StudioBaseController
{
    /** Every answer from /go says it came from here (the short-address check looks for it). */
    public const MARK = 'X-Studio-Links';

    public function go(Request $request)
    {
        $code = $request->query('c');
        $code = is_string($code) ? $code : '';
        $link = null;
        if (preg_match('/^[A-Za-z0-9]{4,16}$/', $code)) {
            try {
                $link = StudioShortLink::where('code', $code)->where('delete_status', 'active')->first(['id', 'code', 'targetUrl']);
            } catch (Throwable $e) {
                Log::warning('Studio links: could not look up a short link', ['code' => $code, 'error' => $e->getMessage()]);
            }
        }
        $target = $link ? trim((string) $link->targetUrl) : '';
        if (! $link || ! preg_match('~^https?://~i', $target)) {
            return $this->missing();
        }

        // counted after the answer has gone out (the redirect never waits on the log; any failure is only logged)
        $done = false;
        app()->terminating(function () use (&$done, $link, $request) {
            if ($done) {
                return;
            }
            $done = true;
            try {
                StudioLinks::record($link, $request);
            } catch (Throwable $e) {
                Log::warning('Studio links: a click was not recorded', ['linkId' => $link->id, 'error' => $e->getMessage()]);
            }
        });

        return redirect()->away($target, 302)->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'X-Robots-Tag' => 'noindex, nofollow',
            self::MARK => '1',
        ]);
    }

    /** enabled, utm (switches), base (the short address; checked to reach this app). */
    public function settings(Request $request)
    {
        $v = Validator::make($request->all(), ['base' => 'nullable|string|max:120'], ['base.max' => 'The short link address is too long.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $raw = trim((string) $request->input('base'));
        $base = StudioLinks::cleanBase($raw);
        $host = $base !== null ? (string) parse_url($base, PHP_URL_HOST) : '';
        if ($raw !== '' && ($base === null || ! str_contains($host, '.') || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP))) {
            return $this->fail('The short link address is a plain web address like https://go.anee.io (a domain, no path after it).');
        }
        if ($base !== null && rtrim((string) config('app.url'), '/') !== $base && $base !== StudioLinks::cleanBase((string) StudioSetting::get('links.base', ''))) {
            $problem = $this->reaches($base);
            if ($problem !== null) {
                return $this->fail($problem);
            }
        }
        $uid = $this->uid();
        StudioSetting::put('links.enabled', $request->boolean('enabled') ? '1' : '0', false, $uid);
        StudioSetting::put('links.utm', $request->boolean('utm') ? '1' : '0', false, $uid);
        StudioSetting::put('links.base', $base, false, $uid);

        return $this->ok(['enabled' => StudioLinks::enabled(), 'utm' => StudioLinks::utmOn(), 'base' => StudioLinks::base()], 'Link settings saved.');
    }

    /** ?days=7|30|90&brand=&channel= */
    public function data(Request $request)
    {
        $days = (int) $request->input('days', 30);
        if (! in_array($days, StudioAnalyticsController::RANGES, true)) {
            $days = 30;
        }
        $brand = $request->filled('brand') ? (int) $request->input('brand') : null;
        $channel = (string) $request->input('channel', '');
        $channel = array_key_exists($channel, StudioLinks::CHANNELS) ? $channel : null;

        return $this->ok(StudioLinks::report($this->uid(), $days, $brand ?: null, $channel));
    }

    // ------------------------------------------------------------------

    /** A short address must answer from this app before posts carry it; null when it does. */
    private function reaches(string $base): ?string
    {
        $host = parse_url($base, PHP_URL_HOST);
        try {
            $res = Http::timeout(8)->withoutRedirecting()->withHeaders(['User-Agent' => 'DS AXIS link check'])->get($base . '/go', ['c' => '0']);
            if ($res->header(self::MARK) === '1') {
                return null;
            }
            $why = 'it answered, but not from DS AXIS (' . $res->status() . ')';
        } catch (Throwable $e) {
            $why = 'it could not be reached';
        }

        return $host . ' does not reach DS AXIS yet (' . $why . '). Add ' . $host . ' as a domain of this app in Laravel Cloud and point its DNS there, wait until it works, then save it here. Until then the short links use ' . parse_url((string) config('app.url'), PHP_URL_HOST) . '.';
    }

    /** An unknown or removed code: a tiny page (no session, nothing else of the app). */
    private function missing()
    {
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>Link not found</title><style>body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;'
            . 'background:#f5f6f8;color:#1f2937;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px;box-sizing:border-box}'
            . 'main{max-width:26rem;text-align:center}h1{font-size:1.3rem;margin:0 0 .5rem}p{color:#4b5563;margin:0}</style></head>'
            . '<body><main><h1>This link is not available</h1><p>It may have been mistyped, or it was removed.</p></main></body></html>';

        return response($html, 404, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, max-age=0',
            'X-Robots-Tag' => 'noindex, nofollow',
            self::MARK => '1',
        ]);
    }
}
