<?php

namespace App\Modules\SeoManager\Http\Middleware;

use App\Modules\SeoManager\Services\Behavior\SiteBehavior;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS for the visitor behaviour collector (/api/seo-bh/*) only: the answer may be read by the
 * website the key belongs to (its own origin, www. or not), and by nobody else.
 *
 * The app's own CORS (Illuminate\Http\Middleware\HandleCors, config/cors.php) allows every origin on
 * api/* and answers a browser's OPTIONS itself. This one is put FIRST in the global middleware by
 * SeoManagerServiceProvider, so it runs after HandleCors on the way out: it takes HandleCors's
 * Access-Control-* headers off and sets the site's own. Every other address passes untouched.
 */
class BehaviorCors
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (!$request->is('api/seo-bh/*')) {
            return $response;
        }
        foreach (array_keys($response->headers->all()) as $h) {
            if (str_starts_with($h, 'access-control-')) {
                $response->headers->remove($h);
            }
        }
        $response->headers->set('Vary', 'Origin', false);
        $response->headers->set('Cache-Control', 'no-store');
        $site = SiteBehavior::siteForKey((string) $request->query('k', ''));
        $origin = $site ? SiteBehavior::allowedOrigin($site, (string) $request->headers->get('Origin', '')) : null;
        if ($origin === null) {
            return $response;
        }
        $response->headers->set('Access-Control-Allow-Origin', $origin);
        if ($request->isMethod('OPTIONS')) {
            $response->headers->set('Access-Control-Allow-Methods', 'POST, OPTIONS');
            $response->headers->set('Access-Control-Allow-Headers', 'Content-Type');
            $response->headers->set('Access-Control-Max-Age', '86400');
        }

        return $response;
    }
}
