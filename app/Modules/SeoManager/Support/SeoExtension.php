<?php

namespace App\Modules\SeoManager\Support;

use RuntimeException;
use ZipArchive;

/**
 * The "DS AXIS SEO Helper" Chrome extension (2026-12-18), kept in resources/seo-extension and
 * handed out as a .zip from SEO Manager > Settings with this server's address in config.js.
 * Same pattern as the Swipe File extension (App\Services\Studio\StudioSwipeExtension).
 */
final class SeoExtension
{
    public const FOLDER_IN_ZIP = 'ds-axis-seo-helper';

    public static function folder(): string
    {
        return resource_path('seo-extension');
    }

    public static function version(): string
    {
        $manifest = json_decode((string) @file_get_contents(self::folder() . '/manifest.json'), true);

        return (string) ($manifest['version'] ?? '0.0.0');
    }

    /** Builds the .zip in storage/app/tmp and returns its path. */
    public static function zip(string $serverUrl): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('This server cannot make .zip files (PHP zip extension missing).');
        }
        $root = self::folder();
        if (!is_file($root . '/manifest.json')) {
            throw new RuntimeException('The extension files are missing from this server.');
        }
        $dir = storage_path('app/tmp');
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not prepare a folder for the download.');
        }
        $path = $dir . '/seo-extension-' . bin2hex(random_bytes(6)) . '.zip';

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not make the .zip file.');
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if ($relative === 'config.js') {
                continue;
            }
            $zip->addFile($file->getPathname(), self::FOLDER_IN_ZIP . '/' . $relative);
        }
        $zip->addFromString(self::FOLDER_IN_ZIP . '/config.js', self::config($serverUrl));
        $zip->close();

        return $path;
    }

    public static function config(string $serverUrl): string
    {
        return "// Written by DS AXIS when this copy was downloaded.\n"
            . 'self.AXIS_DEFAULTS = ' . json_encode(['serverUrl' => rtrim($serverUrl, '/')], JSON_UNESCAPED_SLASHES) . ";\n";
    }
}
