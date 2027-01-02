<?php

namespace App\Modules\VetDentistry\Services\WordPress;

use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Behavior\SiteBehavior;
use App\Modules\VetDentistry\Models\VdWpSite;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use ZipArchive;

/**
 * The WordPress sites with a DS AXIS plugin (2027-01-02, resources/wordpress/CONTRACT.md): checking
 * the connection (ping), the plugin's hello, the plugin .zip files, and the main website's link to
 * SEO Manager (a SEO Manager site of the same address, the visitor behaviour snippet on its pages).
 */
class WpSites
{
    public const PLUGINS = [
        'seo' => ['folder' => 'dsaxis-seo-connector', 'name' => 'DS AXIS SEO Connector', 'role' => 'main'],
        'course' => ['folder' => 'dsaxis-course-connector', 'name' => 'DS AXIS Course Connector', 'role' => 'course'],
    ];

    /** The plugin's own folder (resources/wordpress/<folder>). */
    public static function pluginDir(string $plugin): string
    {
        return resource_path('wordpress/' . (self::PLUGINS[$plugin]['folder'] ?? '-'));
    }

    /** The plugin's version from its main file's header, or null when the files are not here. */
    public static function pluginVersion(string $plugin): ?string
    {
        $main = self::pluginDir($plugin) . '/' . (self::PLUGINS[$plugin]['folder'] ?? '-') . '.php';
        if (!is_file($main)) {
            return null;
        }
        $head = (string) file_get_contents($main, false, null, 0, 4000);

        return preg_match('/^[ \t\/*#@]*Version:\s*([0-9][0-9a-z.\-]*)/mi', $head, $m) ? $m[1] : null;
    }

    /** A .zip WordPress can install (Plugins > Add New > Upload): the plugin's folder inside. Its path in storage/app/tmp. */
    public static function zip(string $plugin): string
    {
        $p = self::PLUGINS[$plugin] ?? null;
        $root = self::pluginDir($plugin);
        if (!$p || !is_dir($root)) {
            throw new RuntimeException('That plugin\'s files are not on this server yet.');
        }
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('This server cannot make .zip files (PHP zip extension missing).');
        }
        $dir = storage_path('app/tmp');
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not prepare a folder for the download.');
        }
        $path = $dir . '/' . $p['folder'] . '-' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not make the .zip file.');
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if ($relative === '' || str_starts_with(basename($relative), '.')) {
                continue;
            }
            $zip->addFile($file->getPathname(), $p['folder'] . '/' . $relative);
        }
        $zip->close();

        return $path;
    }

    /** ping: the site's plugin, WordPress, its SEO plugin / LearnDash / Keap bridge; marks it connected or says why not. */
    public static function check(VdWpSite $site): array
    {
        try {
            // (the call itself: WpClient::check() answers {ok, data} and never throws)
            $info = WpClient::for($site)->call('ping', [], 20);
        } catch (WpError $e) {
            $site->forceFill(['status' => 'error', 'lastError' => mb_substr($e->getMessage(), 0, 500)])->save();
            throw $e;
        }
        $want = self::PLUGINS[$site->plugin()]['folder'] ?? '';
        if (($info['plugin'] ?? null) !== $site->plugin()) {
            $site->forceFill(['status' => 'error', 'lastError' => 'The site answered with the other plugin. Install the ' . (self::PLUGINS[$site->plugin()]['name'] ?? $want) . ' there.'])->save();
            throw new WpError('not_allowed', 'The site answered with the other DS AXIS plugin. Install the ' . (self::PLUGINS[$site->plugin()]['name'] ?? $want) . ' there.');
        }
        $site->forceFill(['status' => 'connected', 'lastError' => null, 'lastSeenAt' => now(), 'info' => self::keepInfo($info)])->save();

        return (array) $site->info;
    }

    /** Only the known fields of a ping / hello (never anything else a site sends). */
    public static function keepInfo(array $info): array
    {
        $keep = ['plugin', 'version', 'wp', 'php', 'name', 'home', 'siteurl', 'timezone', 'permalinks', 'https', 'multisite', 'seo_plugin', 'learndash', 'keap_bridge', 'time'];
        $out = [];
        foreach ($keep as $k) {
            if (array_key_exists($k, $info) && (is_scalar($info[$k]) || $info[$k] === null)) {
                $out[$k] = is_string($info[$k]) ? mb_substr($info[$k], 0, 190) : $info[$k];
            }
        }

        return $out;
    }

    /**
     * The plugin's hello (CONTRACT.md section 4): the site by its key, the signature, the time and a
     * nonce never seen in the last 10 minutes. The site, or an exception with the refusal's code.
     */
    public static function hello(Request $request): VdWpSite
    {
        $key = (string) $request->header('X-DSAXIS-Site', '');
        $time = (string) $request->header('X-DSAXIS-Time', '');
        $nonce = (string) $request->header('X-DSAXIS-Nonce', '');
        $sig = strtolower((string) $request->header('X-DSAXIS-Signature', ''));
        if (!preg_match('/^ws_[a-z0-9]{24}$/', $key) || !ctype_digit($time) || !preg_match('/^[a-f0-9]{32}$/', $nonce) || !preg_match('/^[a-f0-9]{64}$/', $sig)) {
            throw new WpError('bad_signature', 'The call is not signed.', 401);
        }
        $site = VdWpSite::active()->where('siteKey', $key)->first();
        if (!$site) {
            throw new WpError('bad_signature', 'DS AXIS does not know this site key. Paste the connection code again.', 401);
        }
        $body = (string) $request->getContent();
        $expect = hash_hmac('sha256', $time . "\n" . $nonce . "\nhello\n" . $body, (string) $site->secret);
        if (!hash_equals($expect, $sig)) {
            throw new WpError('bad_signature', 'The signature does not match. Paste the connection code again (it may have been made new).', 401);
        }
        if (abs(time() - (int) $time) > (int) config('vetdentistry.wordpress.clock_skew', 300)) {
            throw new WpError('clock', 'The site\'s clock is more than 5 minutes off.', 401);
        }
        if (!Cache::add('vd-wp-hello-nonce:' . $site->id . ':' . $nonce, 1, 600)) {
            throw new WpError('replay', 'This call was already made.', 401);
        }
        $info = json_decode($body, true);
        if (($info['plugin'] ?? null) !== $site->plugin()) {
            throw new WpError('not_allowed', 'This code is for the ' . (self::PLUGINS[$site->plugin()]['name'] ?? 'other plugin') . '.', 403);
        }
        $site->forceFill(['status' => 'connected', 'lastError' => null, 'lastSeenAt' => now(), 'info' => self::keepInfo(is_array($info) ? $info : [])])->save();

        return $site;
    }

    /** The SEO Manager site with the main website's address (the first, of anyone), or null. */
    public static function seoSite(VdWpSite $site, ?int $userId = null): ?SeoSite
    {
        $host = SeoSite::hostOf(SeoSite::normalUrl((string) $site->url));
        if ($host === '') {
            return null;
        }
        try {
            return SeoSite::active()->where('host', $host)->when($userId, fn ($q) => $q->forUser($userId))->orderBy('id')->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** The visitor behaviour snippet for the main website (from its SEO Manager site), or null. */
    public static function snippetFor(VdWpSite $site): ?string
    {
        if ($site->role !== 'main') {
            return null;
        }
        $seo = self::seoSite($site);

        return $seo ? SiteBehavior::snippet($seo) : null;
    }

    /** Puts the snippet on the site's pages now (settings_set). */
    public static function pushSnippet(VdWpSite $site): bool
    {
        $snippet = self::snippetFor($site);
        WpClient::for($site)->call('settings_set', ['snippet' => $snippet]);

        return $snippet !== null;
    }

    /**
     * The main website in SEO Manager for this account: its own SEO Manager site of the same address,
     * made when it has none (business Veterinary Dentistry, the WordPress sitemap). Then the snippet goes
     * on the site's pages. [site, made?]
     */
    public static function linkSeo(VdWpSite $site, int $userId): array
    {
        if ($site->role !== 'main') {
            throw new RuntimeException('Only the main website goes into SEO Manager.');
        }
        $seo = self::seoSite($site, $userId);
        $made = false;
        if (!$seo) {
            $url = SeoSite::normalUrl((string) $site->url);
            $seo = SeoSite::create([
                'usersId' => $userId, 'businessKey' => (string) config('vetdentistry.company.key', 'vetdentistry'),
                'name' => mb_substr((string) $site->name, 0, 120), 'url' => $url, 'host' => SeoSite::hostOf($url),
                'sitemapUrl' => rtrim($url, '/') . '/wp-sitemap.xml', 'delete_status' => 'active',
            ]);
            $made = true;
        }
        $site->forceFill(['seoSiteId' => $seo->id])->save();

        return [$seo, $made];
    }

    /** "5 minutes ago" for a time, or "never". */
    public static function ago($at): string
    {
        if (!$at) {
            return 'never';
        }

        return Carbon::parse($at)->timezone('Asia/Manila')->diffForHumans();
    }
}
