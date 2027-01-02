<?php

namespace App\Modules\VetDentistry\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\VetDentistry\Models\VdWpSite;
use App\Modules\VetDentistry\Services\WordPress\WpError;
use App\Modules\VetDentistry\Services\WordPress\WpSites;
use App\Support\ModuleAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * Veterinary Dentistry > WordPress sites (2027-01-02, /vd-wordpress): the main website (the DS AXIS
 * SEO Connector, for SEO Manager) and the course site (the DS AXIS Course Connector, for Email support):
 * add a site, its connection code for the plugin, Check connection, the plugins' .zip files.
 * The main website is managed by who has the SEO Manager part, the course site by who has Email support.
 */
class VdWordPressController extends Controller
{
    private function ok($data = null, string $message = 'Done.')
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    private function fail(string $message, int $status = 422)
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    public static function canManage(string $role): bool
    {
        return ModuleAccess::can($role === 'course' ? 'vd.support' : 'vd.seo');
    }

    private function installed(): bool
    {
        return Schema::hasTable('vd_wp_sites');
    }

    public function index()
    {
        $sites = $this->installed() ? VdWpSite::active()->orderBy('role')->orderBy('id')->get() : collect();
        $plugins = [];
        foreach (WpSites::PLUGINS as $key => $p) {
            $plugins[$key] = $p + ['version' => WpSites::pluginVersion($key), 'canManage' => self::canManage($p['role'])];
        }

        return view('vd::wordpress.index', [
            'sites' => $sites,
            'plugins' => $plugins,
            'roles' => VdWpSite::ROLES,
            'canMain' => self::canManage('main'),
            'canCourse' => self::canManage('course'),
        ]);
    }

    /** Add a site (role, name, address) or change one's name and address. */
    public function save(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('Veterinary Dentistry is not set up on this server yet (its tables are missing).', 503);
        }
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'role' => 'required_without:id|in:' . implode(',', array_keys(VdWpSite::ROLES)),
            'name' => 'required|string|max:120',
            'url' => ['required', 'string', 'max:255', 'regex:#^(https?://)?[a-z0-9.-]+\.[a-z]{2,}(:\d+)?(/[^\s]*)?$#i'],
        ], [
            'role.required_without' => 'Pick which site it is: the main website or the course site.',
            'role.in' => 'Pick the main website or the course site.',
            'name.required' => 'Give the site a name.',
            'url.required' => 'Type the site\'s address.',
            'url.regex' => 'That does not look like a website address (example: https://example.com).',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $site = $request->filled('id') ? VdWpSite::active()->find((int) $request->input('id')) : null;
        if ($request->filled('id') && !$site) {
            return $this->fail('Site not found.', 404);
        }
        $role = $site ? $site->role : (string) $request->input('role');
        if (!self::canManage($role)) {
            return $this->fail('Your account cannot change the ' . (VdWpSite::ROLES[$role] ?? 'site') . '.', 403);
        }
        $url = VdWpSite::cleanUrl((string) $request->input('url'));
        $dupe = VdWpSite::active()->where('role', $role)->where('url', $url)->when($site, fn ($q) => $q->where('id', '!=', $site->id))->exists();
        if ($dupe) {
            return $this->fail('That site is already here.');
        }
        if ($site) {
            $changed = $site->url !== $url;
            $site->forceFill(['name' => trim((string) $request->input('name')), 'url' => $url] + ($changed ? ['status' => 'new'] : []))->save();

            return $this->ok(['id' => $site->id], 'Site saved.' . ($changed ? ' Press Check connection.' : ''));
        }
        $site = VdWpSite::make($role, trim((string) $request->input('name')), $url, (int) Auth::id());

        return $this->ok(['id' => $site->id, 'code' => $site->connectionCode()], 'Site added. Install the plugin there and paste its connection code.');
    }

    /** The connection code to paste into the plugin (it carries the secret: only for who manages the site). */
    public function code(Request $request)
    {
        $site = $this->site($request);
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        if (!self::canManage($site->role)) {
            return $this->fail('Your account cannot see this site\'s connection code.', 403);
        }
        if ($request->boolean('fresh')) {
            $site->rotateSecret();
        }

        return $this->ok(['code' => $site->connectionCode(), 'plugin' => WpSites::PLUGINS[$site->plugin()]['name']],
            $request->boolean('fresh') ? 'A new code: the old one stopped working. Paste this one into the plugin.' : 'Copy the code into the plugin.');
    }

    public function check(Request $request)
    {
        $site = $this->site($request);
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        try {
            $info = WpSites::check($site);
        } catch (WpError $e) {
            return $this->fail('Not connected: ' . $e->getMessage());
        }
        $bits = array_filter([
            isset($info['wp']) ? 'WordPress ' . $info['wp'] : null,
            isset($info['version']) ? 'plugin ' . $info['version'] : null,
            ($info['seo_plugin'] ?? 'none') !== 'none' && $site->role === 'main' ? 'SEO plugin: ' . $info['seo_plugin'] : null,
            !empty($info['learndash']) ? 'LearnDash ' . $info['learndash'] : null,
            $site->role === 'course' ? 'Keap bridge: ' . ($info['keap_bridge'] ?? 'none') : null,
        ]);

        return $this->ok(['info' => $info], 'Connected' . ($bits ? ' (' . implode(', ', $bits) . ').' : '.'));
    }

    public function destroy(Request $request)
    {
        $site = $this->site($request);
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        if (!self::canManage($site->role)) {
            return $this->fail('Your account cannot remove this site.', 403);
        }
        $site->forceFill(['delete_status' => 'deleted', 'status' => 'new'])->save();

        return $this->ok(null, $site->name . ' removed. The plugin there stops answering DS AXIS; uninstall it too.');
    }

    /** ?plugin=seo|course: the plugin's .zip. */
    public function plugin(Request $request)
    {
        $plugin = (string) $request->query('plugin');
        if (!isset(WpSites::PLUGINS[$plugin])) {
            abort(404);
        }
        try {
            $path = WpSites::zip($plugin);
        } catch (\RuntimeException $e) {
            return redirect()->route('vd-wordpress.index')->with('error', $e->getMessage());
        }
        $name = WpSites::PLUGINS[$plugin]['folder'] . '-' . (WpSites::pluginVersion($plugin) ?: '1.0.0') . '.zip';

        return response()->download($path, $name, ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }

    private function site(Request $request): ?VdWpSite
    {
        return $this->installed() ? VdWpSite::active()->find((int) $request->input('id')) : null;
    }
}
