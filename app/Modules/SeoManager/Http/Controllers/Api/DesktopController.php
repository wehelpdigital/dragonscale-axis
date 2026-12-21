<?php

namespace App\Modules\SeoManager\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * /api/seo-app/v1/* for the "DS AXIS Desktop" app (SeoAppToken checked the key). Every answer is
 * {success, data} or {success: false, error: {code, message}}.
 *
 *   POST hello    {folders: [siteId]}                       -> is a run due, the sites, the latest app
 *   POST start    {trigger: schedule|now}                   -> {runId, status, sites: [{id, name, url, sitemap, texts, code}], person}
 *   POST beat     {runId, lines?: []}                       -> the run is alive; its log lines
 *   POST approve  {runId, issueId, value}                   -> a title / description Claude wrote, changed on the page
 *   POST result   {runId, itemId, state, note?, commit?}    -> fixed | not_possible | failed | held
 *   POST pushed   {runId, siteId, commit}                   -> the site's code went out: its sitemap follows
 *   POST finish   {runId, status: done|failed, error?, lines?}
 */
class DesktopController extends Controller
{
    private function setting(Request $request): SeoSetting
    {
        return $request->attributes->get('seoSetting');
    }

    private static function ok($data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data]);
    }

    private static function error(string $message, int $status = 422, string $code = 'refused'): JsonResponse
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }

    private static function lines(Request $request): array
    {
        return array_slice(array_map('strval', array_filter((array) $request->input('lines', []), 'is_scalar')), 0, 500);
    }

    public function hello(Request $request)
    {
        $folders = array_filter((array) $request->input('folders', []), 'is_numeric');

        return self::ok(DesktopApp::hello($this->setting($request), $folders));
    }

    public function start(Request $request)
    {
        $s = $this->setting($request);
        try {
            $out = DB::transaction(fn () => DesktopApp::start($s, (string) $request->input('trigger', 'now'), $s->appMachine, $s->appVersion));
        } catch (RuntimeException $e) {
            return self::error($e->getMessage(), 409, 'busy');
        }

        return self::ok($out);
    }

    public function beat(Request $request)
    {
        try {
            $run = DesktopApp::run((int) $this->setting($request)->usersId, $request->input('runId'));
        } catch (RuntimeException $e) {
            return self::error($e->getMessage(), 404, 'not_found');
        }
        $run->addLines(self::lines($request));
        $run->beatAt = Carbon::now();
        $run->save();

        return self::ok(['status' => $run->status]);
    }

    public function approve(Request $request)
    {
        $uid = (int) $this->setting($request)->usersId;
        $value = trim((string) $request->input('value'));
        try {
            $run = DesktopApp::run($uid, $request->input('runId'));
            $issue = SeoIssue::active()->forUser($uid)->find((int) $request->input('issueId'));
            if (!$issue) {
                throw new RuntimeException('That problem is not known.');
            }
            if ($value === '' || mb_strlen($value) > 400) {
                throw new RuntimeException('Send the new text (at most 400 characters).');
            }
            $r = DB::transaction(fn () => DesktopApp::approve($run, $issue, $value));
        } catch (RuntimeException $e) {
            return self::error($e->getMessage());
        }

        return self::ok($r);
    }

    public function result(Request $request)
    {
        $uid = (int) $this->setting($request)->usersId;
        $state = (string) $request->input('state');
        if (!in_array($state, ['fixed', 'not_possible', 'failed', 'held'], true)) {
            return self::error('state: fixed, not_possible, failed or held.');
        }
        try {
            $run = DesktopApp::run($uid, $request->input('runId'));
            $item = DesktopApp::item($uid, $request->input('itemId'));
            $message = DB::transaction(fn () => DesktopApp::result($run, $item, $state, $request->input('note'), $request->input('commit')));
        } catch (RuntimeException $e) {
            return self::error($e->getMessage());
        }

        return self::ok(['message' => $message]);
    }

    public function pushed(Request $request)
    {
        $uid = (int) $this->setting($request)->usersId;
        try {
            $run = DesktopApp::run($uid, $request->input('runId'));
        } catch (RuntimeException $e) {
            return self::error($e->getMessage(), 404, 'not_found');
        }
        $site = SeoSite::active()->forUser($uid)->find((int) $request->input('siteId'));
        if (!$site) {
            return self::error('That website is not known.', 404, 'not_found');
        }
        DesktopApp::pushed($run, $site);

        return self::ok(['sitemapAt' => $site->sitemapDueAt ? $site->sitemapDueAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null]);
    }

    public function finish(Request $request)
    {
        try {
            $run = DesktopApp::run((int) $this->setting($request)->usersId, $request->input('runId'));
        } catch (RuntimeException $e) {
            return self::error($e->getMessage(), 404, 'not_found');
        }
        $run->addLines(self::lines($request));
        $status = $request->input('status') === 'failed' ? 'failed' : 'done';
        $run->forceFill([
            'status' => $status, 'finishedAt' => Carbon::now(), 'beatAt' => Carbon::now(),
            'error' => $status === 'failed' ? mb_substr((string) $request->input('error', 'It did not finish.'), 0, 500) : null,
        ])->save();

        return self::ok($run->toBrief());
    }
}
