<?php

namespace App\Modules\SeoManager\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Services\Ubersuggest;
use App\Modules\SeoManager\Support\SeoExtension;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/seo-ext/v1/* for the "DS AXIS SEO Helper" extension (SeoExtensionToken has already
 * checked the key; the admin's settings row is the 'seoSetting' attribute). It keeps what the
 * admin looks at on Ubersuggest; the look-ups DS AXIS needs itself go through the official
 * connection (UbLookups).
 *
 *   GET  ping     -> {success, data: {latest, ubBase}}
 *   POST capture  {pageUrl, apiUrl, body, request?} -> {success, data: {id, kind, query, rows, site}}
 *
 * next and done are for the extension's first version (1.0.0), which also opened queued
 * look-ups: there is never one for it any more.
 */
class ExtensionController extends Controller
{
    private function setting(Request $request): SeoSetting
    {
        return $request->attributes->get('seoSetting');
    }

    private static function error(string $code, string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }

    /** Is this address on Ubersuggest (the web app's own host or its API hosts)? */
    public static function ubersuggestHost(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $base = strtolower((string) parse_url((string) config('seo.ubersuggest.base'), PHP_URL_HOST));

        return $host !== '' && ($host === $base || Ubersuggest::among($host, ['ubersuggest.com', 'neilpatel.com']));
    }

    public function ping(Request $request)
    {
        return response()->json(['success' => true, 'data' => [
            'latest' => SeoExtension::version(),
            'jobsOn' => true,   // read by 1.0.0
            'ubBase' => rtrim((string) config('seo.ubersuggest.base'), '/'),
        ]]);
    }

    public function capture(Request $request)
    {
        $s = $this->setting($request);
        $pageUrl = mb_substr((string) $request->input('pageUrl'), 0, 2000);
        $apiUrl = mb_substr((string) $request->input('apiUrl'), 0, 2000);
        $body = (string) $request->input('body');
        if (!self::ubersuggestHost($pageUrl)) {
            return self::error('not_ubersuggest', 'Only Ubersuggest pages are read.');
        }
        if ($body === '' || strlen($body) > 8 * 1024 * 1024) {
            return self::error('bad_body', 'Nothing to read, or too big.');
        }
        $cap = Ubersuggest::capture((int) $s->usersId, $pageUrl, $apiUrl, $body, mb_substr((string) $request->input('request'), 0, 20000));
        if (!$cap) {
            return response()->json(['success' => true, 'data' => null]);   // not SEO data: ignored
        }

        return response()->json(['success' => true, 'data' => [
            'id' => $cap->id, 'kind' => $cap->kind, 'label' => Ubersuggest::KINDS[$cap->kind] ?? $cap->kind,
            'query' => $cap->query, 'rows' => (int) $cap->rows, 'site' => optional($cap->siteId ? \App\Modules\SeoManager\Models\SeoSite::find($cap->siteId) : null)->name,
        ]]);
    }

    public function next()
    {
        return response()->json(['success' => true, 'data' => ['job' => null]]);
    }

    public function done()
    {
        return response()->json(['success' => true]);
    }
}
