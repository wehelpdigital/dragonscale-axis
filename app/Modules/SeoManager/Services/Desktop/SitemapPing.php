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
 * It goes to the site's property on which the service account is Full or Owner; when Google says no,
 * the error says what Search Console shows for the account. "Send now" in Settings sends it at once.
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
            $res = Http::timeout(15)->withHeaders(['User-Agent' => 'DS-AXIS-SEO/1.0 (sitemap check)'])->get($map);
            if (!$res->successful()) {
                throw new RuntimeException('The sitemap ' . $map . ' does not open yet (HTTP ' . $res->status() . ').');
            }
            ['property' => $property, 'seen' => $seen] = $google->sitemapProperty($site, $map);
            if (!$property) {
                $site->update(['sitemapDueAt' => null, 'sitemapError' => mb_substr('Not sent: Search Console does not show ' . $google->email() . ' on any property of ' . $site->host . '. Add exactly this email in Search Console > Settings > Users and permissions > Add user, with Full permission, then press Send now.', 0, 300)]);

                return false;
            }
            try {
                $google->submitSitemap($property, $map);
            } catch (RuntimeException $e) {
                if ($e->getCode() !== 403) {
                    throw $e;
                }
                throw new RuntimeException($google->refusedSitemap($property, $seen, preg_replace('/^Search Console did not take the sitemap: | Give .*$/s', '', $e->getMessage())), 403);
            }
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
