<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Services\OpenTracker;
use Illuminate\Http\Request;

/**
 * The open tracker's picture (/outreach-open?t={trackingId}): a 1x1 transparent GIF,
 * the same for every request, so an unknown or old link shows nothing broken. A GET
 * marks that send opened (OpenTracker::record); a HEAD only answers.
 */
class OpenController extends Controller
{
    public function pixel(Request $request, OpenTracker $tracker)
    {
        if ($request->isMethod('GET')) {
            $tracker->record((string) $request->query('t', ''), (string) $request->userAgent());
        }

        return response(base64_decode(OpenTracker::GIF), 200, [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
