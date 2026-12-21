<?php

namespace App\Modules\SeoManager\Services\Desktop;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Google;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * After a change went live (the desktop app pushed a site's code, or DS AXIS changed a page title),
 * the site's sitemap is sent to Google Search Console again (sitemaps.submit), so Google reads the
 * pages again soon. Google decides when it indexes; this only asks it to look. The sitemap must
 * open first (the site may still be going live): it is tried again every 30 minutes, 4 times.
 */
final class SitemapPing
{
    const TRIES = 4;
    const AGAIN_MINUTES = 30;

    /** seo:work. Returns how many sitemaps were sent. */
    public static function work(int $max = 10): int
    {
        if (!DesktopApp::ready()) {
            return 0;
        }
        $n = 0;
        foreach (SeoSite::active()->whereNotNull('sitemapDueAt')->where('sitemapDueAt', '<=', Carbon::now())->orderBy('sitemapDueAt')->limit($max)->get() as $site) {
            $n += self::send($site) ? 1 : 0;
        }

        return $n;
    }

    public static function send(SeoSite $site): bool
    {
        $google = Google::for(SeoSetting::for((int) $site->usersId));
        if (!$google) {
            $site->update(['sitemapDueAt' => null, 'sitemapError' => 'Not sent: there is no Google key in SEO Manager > Settings.']);

            return false;
        }
        $map = $site->sitemap();
        try {
            $res = Http::timeout(20)->withHeaders(['User-Agent' => 'DS-AXIS-SEO/1.0 (sitemap check)'])->get($map);
            if (!$res->successful()) {
                throw new RuntimeException('The sitemap ' . $map . ' does not open yet (HTTP ' . $res->status() . ').');
            }
            $property = $google->gscProperty($site);
            if (!$property) {
                $site->update(['sitemapDueAt' => null, 'sitemapError' => mb_substr('Not sent: Search Console has no property for ' . $site->host . ' that the service account (' . $google->email() . ') can use.', 0, 300)]);

                return false;
            }
            $google->submitSitemap($property, $map);
        } catch (\Throwable $e) {
            $tries = (int) $site->sitemapTries + 1;
            $site->update([
                'sitemapTries' => $tries, 'sitemapError' => mb_substr($e->getMessage(), 0, 300),
                'sitemapDueAt' => $tries < self::TRIES ? Carbon::now()->addMinutes(self::AGAIN_MINUTES) : null,
            ]);

            return false;
        }
        $site->update(['sitemapDueAt' => null, 'sitemapTries' => 0, 'sitemapSentAt' => Carbon::now(), 'sitemapError' => null]);

        return true;
    }
}
