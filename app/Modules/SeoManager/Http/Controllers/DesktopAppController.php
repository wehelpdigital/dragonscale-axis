<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoAppRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\Desktop\Schedule;
use App\Modules\SeoManager\Services\Desktop\SitemapPing;
use App\Modules\SeoManager\Support\SeoDesktop;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * SEO Manager > Settings > Desktop app: the download, the connection code, the days it fixes and
 * DS AXIS analyzes, "Fix now", and what its runs did (Services\Desktop).
 */
class DesktopAppController extends SeoController
{
    private function notReady()
    {
        return $this->fail('DS AXIS is being updated: the desktop app\'s part is not there yet. Try again in a few minutes.', 503);
    }

    /** Everything the Settings card shows. */
    public static function state(SeoSetting $s): array
    {
        $uid = (int) $s->usersId;
        $sites = SeoSite::active()->forUser($uid)->orderBy('businessKey')->orderBy('name')->get();
        $folders = array_map('intval', (array) ($s->appSites ?: []));
        $analyzeDays = $s->analyzeDays();
        $analyzeTime = $s->analyzeTime();

        return [
            'available' => SeoDesktop::available(),
            'latest' => SeoDesktop::version(),
            'app' => $s->appStatus(),
            'fix' => DesktopApp::schedule($s),
            'readyNew' => (bool) $s->readyNew,
            'fixWhenReady' => DesktopApp::whenReadyInstalled() ? (bool) $s->fixWhenReady : null,   // null: not on this database yet
            'ready' => DesktopApp::readyCount($uid),
            'analyze' => [
                'on' => (bool) $s->autoAnalyze, 'days' => $analyzeDays, 'time' => $analyzeTime, 'label' => Schedule::label($analyzeDays, $analyzeTime),
                'next' => $s->autoAnalyze ? Schedule::when(Schedule::next($analyzeDays, $analyzeTime)) : null,
                'last' => Schedule::when($s->lastAutoAnalyzeAt),
            ],
            'running' => optional(DesktopApp::running($uid))->toBrief(),
            'runs' => SeoAppRun::active()->forUser($uid)->orderByDesc('id')->limit(10)->get()->map(fn (SeoAppRun $r) => $r->toBrief())->values()->all(),
            'sites' => $sites->map(fn (SeoSite $x) => [
                'id' => $x->id, 'name' => $x->name, 'business' => $x->business()['name'] ?? $x->businessKey, 'folder' => in_array((int) $x->id, $folders, true),
                'sitemap' => [
                    'sentAt' => $x->sitemapSentAt ? $x->sitemapSentAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
                    'dueAt' => $x->sitemapDueAt ? $x->sitemapDueAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
                    'error' => $x->sitemapError,
                ],
            ])->values()->all(),
            'days' => Schedule::DAYS,
        ];
    }

    public function status()
    {
        if (!DesktopApp::ready()) {
            return $this->notReady();
        }

        return $this->ok('OK', self::state(SeoSetting::for($this->uid())));
    }

    /** A new connection code (the old one stops working). Shown once. */
    public function key()
    {
        if (!DesktopApp::ready()) {
            return $this->notReady();
        }
        $s = SeoSetting::for($this->uid());
        $token = $s->issueAppToken();

        return $this->ok('New connection code made. Paste it in the desktop app; the old one no longer works.', [
            'code' => SeoDesktop::code(url('/'), $token), 'state' => self::state($s->refresh()),
        ]);
    }

    public function save(Request $request)
    {
        if (!DesktopApp::ready()) {
            return $this->notReady();
        }
        $fixDays = Schedule::days((array) $request->input('fixDays', []), []);
        $analyzeDays = Schedule::days((array) $request->input('analyzeDays', []), []);
        $fixTime = Schedule::time($request->input('fixTime'), '');
        $analyzeTime = Schedule::time($request->input('analyzeTime'), '');
        if ($request->boolean('autoFix') && (!$fixDays || $fixTime === '')) {
            return $this->fail('Pick at least one day and a time for the fixes, or turn them off.');
        }
        if ($request->boolean('autoAnalyze') && (!$analyzeDays || $analyzeTime === '')) {
            return $this->fail('Pick at least one day and a time for the analysis, or turn it off.');
        }
        $s = SeoSetting::for($this->uid());
        $set = [
            'autoFix' => $request->boolean('autoFix'), 'readyNew' => $request->boolean('readyNew'), 'autoAnalyze' => $request->boolean('autoAnalyze'),
            'fixDays' => implode(',', $fixDays ?: $s->fixDays()), 'fixTime' => $fixTime ?: $s->fixTime(),
            'analyzeDays' => implode(',', $analyzeDays ?: $s->analyzeDays()), 'analyzeTime' => $analyzeTime ?: $s->analyzeTime(),
        ];
        if (DesktopApp::whenReadyInstalled() && $request->has('fixWhenReady')) {
            $set['fixWhenReady'] = $request->boolean('fixWhenReady');   // also as soon as a batch is ready (2026-12-31)
        }
        if ($set['autoAnalyze'] && !$s->autoAnalyze) {
            $set['lastAutoAnalyzeAt'] = Carbon::now();   // turned on: it counts from now, it does not run at once
        }
        $s->update($set);

        return $this->ok('Saved.', self::state($s->refresh()));
    }

    /** The app runs at its next look (within 5 minutes). */
    public function now()
    {
        if (!DesktopApp::ready()) {
            return $this->notReady();
        }
        $s = SeoSetting::for($this->uid());
        if (!$s->appStatus()['paired']) {
            return $this->fail('Install the desktop app and paste its connection code first.');
        }
        $s->update(['fixRequestedAt' => Carbon::now()]);
        $ready = DesktopApp::readyCount($this->uid());

        return $this->ok(($s->appStatus()['online'] ? 'The desktop app starts within 5 minutes.' : 'The desktop app starts when your computer is on and it is running.')
            . ($ready ? '' : ' No batch is switched to "Ready to be fixed" yet, so it will find nothing to do.'), self::state($s->refresh()));
    }

    /** "Send now": the site's sitemap to Search Console at once (after a permission was changed, say). */
    public function sitemap(Request $request)
    {
        if (!DesktopApp::ready()) {
            return $this->notReady();
        }
        $site = SeoSite::active()->forUser($this->uid())->find((int) $request->id);
        if (!$site) {
            return $this->fail('That website is not known. Reload the page.', 404);
        }
        $site->update(['sitemapTries' => 0]);
        $sent = SitemapPing::send($site);
        $site->refresh();
        $state = self::state(SeoSetting::for($this->uid()));

        return $sent ? $this->ok('Sent: Search Console has the sitemap of ' . $site->name . ' again. Google reads it soon.', $state)
            : $this->fail($site->sitemapError ?: 'The sitemap was not sent.', 422, $state);
    }

    public function run(Request $request)
    {
        if (!DesktopApp::ready()) {
            return $this->notReady();
        }
        $run = SeoAppRun::active()->forUser($this->uid())->find((int) $request->id);

        return $run ? $this->ok('OK', $run->toBrief(true)) : $this->fail('Run not found.', 404);
    }

    public function download()
    {
        if (!SeoDesktop::available()) {
            return redirect()->route('seo.settings')->with('error', 'The desktop app is not on this server yet.');
        }

        return response()->download(SeoDesktop::exe(), 'DS-AXIS-Desktop-' . SeoDesktop::version() . '.exe', ['Content-Type' => 'application/vnd.microsoft.portable-executable']);
    }
}
