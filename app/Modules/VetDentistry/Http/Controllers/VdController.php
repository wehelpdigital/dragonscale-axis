<?php

namespace App\Modules\VetDentistry\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioPostTarget;
use App\Modules\VetDentistry\Models\VdWpSite;
use App\Modules\VetDentistry\Services\WordPress\WpError;
use App\Modules\VetDentistry\Services\WordPress\WpSites;
use App\Support\ModuleAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Veterinary Dentistry's own pages (2027-01-02): the dashboard (/vd-home), the Group Poster page that
 * leads into Studio for this company (/vd-poster), and the SEO page that puts the main WordPress
 * website into SEO Manager (/vd-seo).
 */
class VdController extends Controller
{
    private function ok($data = null, string $message = 'Done.')
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    private function fail(string $message, int $status = 422)
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    public static function brand(): ?StudioBrand
    {
        try {
            return StudioBrand::active()->where('brandKey', (string) config('vetdentistry.company.key', 'vetdentistry'))->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function home()
    {
        $uid = (int) Auth::id();
        $cards = [];
        if (ModuleAccess::can('vd.poster')) {
            $brand = self::brand();
            $cards['poster'] = [
                'scheduled' => $brand ? StudioPostTarget::active()->forUser($uid)->whereIn('status', ['scheduled', 'processing'])
                    ->whereHas('post', fn ($q) => $q->where('brandId', $brand->id))->count() : 0,
                'groups' => $brand ? StudioAccount::active()->where('brandId', $brand->id)->where('platform', 'fbgroup')->count() : 0,
            ];
        }
        if (ModuleAccess::can('vd.support') && class_exists(\App\Modules\VetDentistry\Services\Support\SupportTickets::class)) {
            try {
                $cards['support'] = ['waiting' => \App\Modules\VetDentistry\Services\Support\SupportTickets::waitingCount()];
            } catch (\Throwable $e) {
                $cards['support'] = ['waiting' => null];
            }
        } elseif (ModuleAccess::can('vd.support')) {
            $cards['support'] = ['waiting' => null];
        }
        if (ModuleAccess::can('vd.seo')) {
            $main = Schema::hasTable('vd_wp_sites') ? VdWpSite::active()->role('main')->orderByDesc('id')->first() : null;
            $seo = $main ? WpSites::seoSite($main, $uid) : null;
            $cards['seo'] = ['site' => $main, 'seo' => $seo];
        }
        if (ModuleAccess::can('vd.events')) {
            $cards['events'] = ['next' => class_exists(\App\Modules\VetDentistry\Models\VdEvent::class) && Schema::hasTable('vd_events')
                ? \App\Modules\VetDentistry\Models\VdEvent::active()->where('startsAt', '>=', now())->orderBy('startsAt')->first() : null];
        }
        if (ModuleAccess::can('vd.classmarker')) {
            $cards['classmarker'] = [];
        }
        $sites = Schema::hasTable('vd_wp_sites') ? VdWpSite::active()->orderBy('role')->get() : collect();

        return view('vd::home', ['cards' => $cards, 'sites' => $sites, 'company' => (string) config('vetdentistry.company.name')]);
    }

    public function poster()
    {
        $brand = self::brand();
        $groups = $brand ? StudioAccount::active()->where('brandId', $brand->id)->where('platform', 'fbgroup')->orderBy('id')->get() : collect();
        $uid = (int) Auth::id();
        $upcoming = $brand ? StudioPostTarget::active()->forUser($uid)->with(['post', 'account'])
            ->whereIn('status', ['scheduled', 'processing', 'failed'])
            ->whereHas('post', fn ($q) => $q->where('brandId', $brand->id))
            ->orderByRaw('CASE WHEN scheduledAt IS NULL THEN 1 ELSE 0 END')->orderBy('scheduledAt')->limit(12)->get() : collect();

        return view('vd::poster', [
            'brand' => $brand,
            'groups' => $groups,
            'upcoming' => $upcoming,
            'links' => array_filter([
                'scheduler' => Route::has('studio-scheduler.index') ? route('studio-scheduler.index') : null,
                'design' => Route::has('studio-design.index') ? route('studio-design.index') : null,
                'posts' => Route::has('studio-posts.index') ? route('studio-posts.index') : null,
                'media' => Route::has('studio-media-library.index') ? route('studio-media-library.index') : null,
                'groups' => Route::has('studio-groups.index') ? route('studio-groups.index') : null,
                'settings' => Route::has('studio-settings.index') ? route('studio-settings.index') : null,
                'drafts' => Route::has('studio-drafts.index') ? route('studio-drafts.index') : null,
            ]),
        ]);
    }

    public function seo()
    {
        $uid = (int) Auth::id();
        $sites = Schema::hasTable('vd_wp_sites') ? VdWpSite::active()->role('main')->orderBy('id')->get() : collect();
        $rows = $sites->map(fn (VdWpSite $s) => ['wp' => $s, 'seo' => WpSites::seoSite($s, $uid)]);

        return view('vd::seo', ['rows' => $rows, 'canMain' => VdWordPressController::canManage('main')]);
    }

    /** The main website into this account's SEO Manager (made when it has none), then the visitor snippet on its pages. */
    public function seoLink(Request $request)
    {
        $site = Schema::hasTable('vd_wp_sites') ? VdWpSite::active()->role('main')->find((int) $request->input('id')) : null;
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        try {
            [$seo, $made] = WpSites::linkSeo($site, (int) Auth::id());
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
        $note = '';
        if ($site->status === 'connected') {
            try {
                WpSites::pushSnippet($site);
                $note = ' The visitor tracking is on its pages now.';
            } catch (WpError $e) {
                $note = ' The visitor tracking could not be put on its pages yet: ' . $e->getMessage();
            }
        } else {
            $note = ' Connect the plugin (WordPress sites), and the visitor tracking goes on its pages.';
        }

        return $this->ok(['seoSiteId' => $seo->id, 'url' => Route::has('seo.site') ? route('seo.site', ['id' => $seo->id]) : null],
            ($made ? $seo->name . ' is in SEO Manager now.' : $seo->name . ' was in SEO Manager already.') . $note . ' Connect Google on its page, then press Analyze.');
    }

    public function seoSnippet(Request $request)
    {
        $site = Schema::hasTable('vd_wp_sites') ? VdWpSite::active()->role('main')->find((int) $request->input('id')) : null;
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        try {
            $on = WpSites::pushSnippet($site);
        } catch (WpError $e) {
            return $this->fail('The site did not take it: ' . $e->getMessage());
        }

        return $this->ok(null, $on ? 'The visitor tracking is on the site\'s pages.' : 'Put the site in SEO Manager first: the tracking belongs to its SEO Manager site.');
    }
}
