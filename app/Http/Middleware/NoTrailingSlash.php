<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A TouristGuide page address never ends in a slash: /resort-guru-behavior/ goes to /resort-guru-behavior.
 *
 * Pages here are one-part addresses with what changes in the query (/x?id=5, never /x/5 or /x/), and
 * Laravel would otherwise answer /x/ with the same page as /x. Production (nginx) does not take the
 * slash off the way the local Apache's public/.htaccess does, so it is done here.
 *
 * Only the addresses in PREFIXES. Not the whole app: some browsers still remember a lasting 301 from
 * /studio to /studio/ and from /seo-manager to /seo-manager/ (from when a public/ folder had that name),
 * and sending /x/ back to /x would loop there. No /resort-guru... folder ever existed under public/.
 * A 302, never a 301, so no browser keeps this one either. Only GET and HEAD (a form's POST must stay
 * a POST); never a real folder under public/ (the web server adds the slash back to a folder).
 */
class NoTrailingSlash
{
    /** Address beginnings this applies to. */
    private const PREFIXES = ['/resort-guru'];

    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->getPathInfo();

        if (($request->isMethod('GET') || $request->isMethod('HEAD')) && strlen($path) > 1 && str_ends_with($path, '/')) {
            $trimmed = rtrim($path, '/');
            if ($this->covered($trimmed) && ! is_dir(public_path(ltrim(rawurldecode($trimmed), '/')))) {
                $query = $request->getQueryString();

                return redirect()->to($request->getSchemeAndHttpHost() . $request->getBaseUrl() . $trimmed
                    . ($query !== null && $query !== '' ? '?' . $query : ''), 302);
            }
        }

        return $next($request);
    }

    private function covered(string $path): bool
    {
        foreach (self::PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '-')) {
                return true;
            }
        }

        return false;
    }
}
