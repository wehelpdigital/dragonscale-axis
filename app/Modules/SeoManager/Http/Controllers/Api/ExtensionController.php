<?php

namespace App\Modules\SeoManager\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoUbCapture;
use App\Modules\SeoManager\Services\Ubersuggest;
use App\Modules\SeoManager\Support\SeoExtension;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /api/seo-ext/v1/* for the "DS AXIS SEO Helper" extension (SeoExtensionToken has already
 * checked the key; the admin's settings row is the 'seoSetting' attribute).
 *
 *   GET  ping     -> {success, data: {latest, jobsOn, ubBase}}
 *   POST capture  {pageUrl, apiUrl, body, jobId?} -> {success, data: {id, kind, query, rows, site}}
 *   GET  next     -> {success, data: {job: {id, kind, query, url} | null}}
 *   POST done     {jobId, ok, error?} -> {success}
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

        return $host !== '' && ($host === $base || str_ends_with($host, '.neilpatel.com') || $host === 'neilpatel.com' || str_ends_with($host, '.ubersuggest.com'));
    }

    public function ping(Request $request)
    {
        $s = $this->setting($request);

        return response()->json(['success' => true, 'data' => [
            'latest' => SeoExtension::version(),
            'jobsOn' => (bool) $s->extJobsOn,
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
        $job = $request->filled('jobId') ? SeoExtJob::forUser($s->usersId)->find((int) $request->jobId) : null;
        $cap = Ubersuggest::capture((int) $s->usersId, $pageUrl, $apiUrl, $body, $job);
        if (!$cap) {
            return response()->json(['success' => true, 'data' => null]);   // not SEO data: ignored
        }
        if ($job) {
            $job->update(['captured' => (int) SeoUbCapture::where('jobId', $job->id)->sum('rows')]);
        }

        return response()->json(['success' => true, 'data' => [
            'id' => $cap->id, 'kind' => $cap->kind, 'label' => Ubersuggest::KINDS[$cap->kind] ?? $cap->kind,
            'query' => $cap->query, 'rows' => (int) $cap->rows, 'site' => optional($cap->siteId ? \App\Modules\SeoManager\Models\SeoSite::find($cap->siteId) : null)->name,
        ]]);
    }

    public function next(Request $request)
    {
        $s = $this->setting($request);
        if (!$s->extJobsOn) {
            return response()->json(['success' => true, 'data' => ['job' => null]]);
        }
        $job = Ubersuggest::next((int) $s->usersId);

        return response()->json(['success' => true, 'data' => ['job' => $job ? [
            'id' => $job->id, 'kind' => $job->kind, 'query' => $job->query, 'url' => $job->url ?: Ubersuggest::pageUrl($job->kind, (string) $job->query),
        ] : null]]);
    }

    public function done(Request $request)
    {
        $s = $this->setting($request);
        $job = SeoExtJob::forUser($s->usersId)->find((int) $request->input('jobId'));
        if (!$job) {
            return self::error('not_found', 'No such look-up.', 404);
        }
        if ($job->status !== SeoExtJob::SENT && $job->status !== SeoExtJob::QUEUED) {
            return response()->json(['success' => true]);
        }
        $captured = (int) SeoUbCapture::where('jobId', $job->id)->sum('rows');
        $ok = $request->boolean('ok') && SeoUbCapture::where('jobId', $job->id)->exists();
        $job->update([
            'status' => $ok ? SeoExtJob::DONE : SeoExtJob::FAILED,
            'doneAt' => Carbon::now(),
            'captured' => $captured,
            'error' => $ok ? null : mb_substr((string) ($request->input('error') ?: 'Ubersuggest showed nothing DS AXIS could read (signed out, or out of daily look-ups?).'), 0, 300),
        ]);

        return response()->json(['success' => true]);
    }
}
