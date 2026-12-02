<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Services\UnsubscribeService;
use Illuminate\Http\Request;

/**
 * The public "stop emailing me" page that every cold email links to. No login: the
 * random per-send token in the link is the only key.
 *
 * GET shows a page with one button (link scanners follow GETs, so a GET alone never
 * unsubscribes anyone). POST does it - from that button, or from Gmail/Yahoo's own
 * unsubscribe button (RFC 8058 one-click, body List-Unsubscribe=One-Click).
 */
class UnsubscribeController extends Controller
{
    public function show(Request $request, UnsubscribeService $service)
    {
        $token = (string) $request->query('t', '');
        $log = $service->findLog($token);

        return response()->view('outreach::unsubscribe', [
            'token' => $log ? $token : null,
            'done' => false,
        ]);
    }

    public function confirm(Request $request, UnsubscribeService $service)
    {
        $token = (string) ($request->query('t') ?: $request->input('t', ''));
        $oneClick = trim((string) $request->input('List-Unsubscribe', '')) === 'One-Click';

        $ok = $service->unsubscribe($token, $oneClick ? 'one-click' : 'unsubscribe page');

        if ($oneClick) {
            return response($ok ? 'Unsubscribed' : 'Unknown link', $ok ? 200 : 404)
                ->header('Content-Type', 'text/plain');
        }

        return response()->view('outreach::unsubscribe', [
            'token' => $ok ? $token : null,
            'done' => $ok,
        ], $ok ? 200 : 404);
    }
}
