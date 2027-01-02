<?php

namespace App\Modules\VetDentistry\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\VetDentistry\Services\WordPress\WpClient;
use App\Modules\VetDentistry\Services\WordPress\WpError;
use App\Modules\VetDentistry\Services\WordPress\WpSites;
use Illuminate\Http\Request;

/**
 * POST /api/vd-wp/v1/hello (2027-01-02, resources/wordpress/CONTRACT.md section 4): a DS AXIS plugin says
 * hello when its connection code is saved and once a day. The site is marked connected with what it
 * runs; the SEO Connector gets the visitor behaviour snippet of its SEO Manager site to print.
 */
class VdWpHelloController extends Controller
{
    public function hello(Request $request)
    {
        try {
            $site = WpSites::hello($request);
        } catch (WpError $e) {
            return response()->json(['ok' => false, 'error' => ['code' => $e->reason, 'message' => $e->getMessage()]], $e->status ?: 401)
                ->header('Cache-Control', 'no-store');
        }

        // signed like the plugin's own answers (X-DSAXIS-Reply over nonce + body), so the plugin can tell this answer is ours
        $body = (string) json_encode(['ok' => true, 'data' => ['snippet' => WpSites::snippetFor($site), 'name' => $site->name]], JSON_UNESCAPED_SLASHES);

        return response($body, 200, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store',
            'X-DSAXIS-Reply' => WpClient::replySignature((string) $site->secret, (string) $request->header('X-DSAXIS-Nonce', ''), $body),
        ]);
    }
}
