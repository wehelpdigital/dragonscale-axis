<?php

namespace App\Http\Controllers\aniSensoAdmin;

use App\Http\Controllers\Controller;
use App\Models\AsSiteSetting;
use Illuminate\Http\Request;

/**
 * The keys anee.io's phone app needs, kept on the shared settings shelf
 * (as_site_settings, key "app.keys", JSON). The app's build reads them from
 * there (anee-app: reference/tools/keys.php), so no key sits in a repo.
 *
 * Only keys that are safe inside an app belong here: anyone can read a key
 * out of an installed app, which is why Google limits it to the app itself.
 * A real secret must never be added to this list.
 */
class AnisystemPhoneAppController extends Controller
{
    public const KEY = 'app.keys';

    public const PACKAGE = 'io.anee.app';

    /** The fingerprints the app is signed with; Google wants each one listed on the key. */
    public const SIGNATURES = [
        'Test builds' => 'E5:00:F0:34:81:F6:BE:58:09:F1:66:B6:5F:02:CD:2F:E0:54:B7:33',
    ];

    public function index()
    {
        $ready = true;
        try {
            AsSiteSetting::query()->count();
        } catch (\Throwable $e) {
            $ready = false;
        }

        return view('aniSensoAdmin.phoneApp.index', [
            'keys' => self::keys(),
            'ready' => $ready,
            'package' => self::PACKAGE,
            'signatures' => self::SIGNATURES,
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'mapsAndroid' => ['nullable', 'string', 'regex:/^AIza[0-9A-Za-z_\-]{35}$/'],
        ], [
            'mapsAndroid.regex' => 'That does not look like a Google Maps key. It starts with AIza and is 39 characters long.',
        ]);

        $keys = self::keys();
        $keys['mapsAndroid'] = (string) ($data['mapsAndroid'] ?? '');

        try {
            AsSiteSetting::put(self::KEY, json_encode($keys));
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('anisenso-phone-app.index')->withInput()->with('error', 'The keys could not be saved. Please try again.');
        }

        return redirect()->route('anisenso-phone-app.index')->with('success', $keys['mapsAndroid'] !== ''
            ? 'Saved. The next build of the phone app will use this key.'
            : 'The Google Maps key was removed. The next build of the phone app will show still satellite pictures.');
    }

    /** @return array<string, string> */
    private static function keys(): array
    {
        $kept = json_decode((string) AsSiteSetting::get(self::KEY, ''), true);

        return is_array($kept) ? $kept : [];
    }
}
