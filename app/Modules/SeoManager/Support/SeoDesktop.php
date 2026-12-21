<?php

namespace App\Modules\SeoManager\Support;

/**
 * The "DS AXIS Desktop" app for Windows (2026-12-21): its source and the built .exe are kept in
 * resources/seo-desktop (src/, build.ps1, dist/DSAxisDesktop.exe, version.txt) and handed out from
 * SEO Manager > Settings. The app is paired with a connection code: this server's address and a key
 * (seoapp_..., only its sha256 is kept), in one line to paste.
 */
final class SeoDesktop
{
    const FILE = 'DSAxisDesktop.exe';
    const CODE_PREFIX = 'DSAXIS1-';

    public static function folder(): string
    {
        return resource_path('seo-desktop');
    }

    public static function exe(): string
    {
        return self::folder() . '/dist/' . self::FILE;
    }

    public static function available(): bool
    {
        return is_file(self::exe());
    }

    public static function version(): string
    {
        $v = trim((string) @file_get_contents(self::folder() . '/version.txt'));

        return preg_match('/^\d+\.\d+\.\d+$/', $v) ? $v : '0.0.0';
    }

    /** What the admin pastes into the app: DSAXIS1-<base64url of {"u": server, "k": key}>. */
    public static function code(string $serverUrl, string $token): string
    {
        $json = json_encode(['u' => rtrim($serverUrl, '/'), 'k' => $token], JSON_UNESCAPED_SLASHES);

        return self::CODE_PREFIX . rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }
}
