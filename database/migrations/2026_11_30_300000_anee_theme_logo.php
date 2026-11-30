<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio: anee.io's trivia cards show anee's own logo, the white one the
 * site uses on dark backgrounds (leaves + "anee.io"). The file ships with the
 * app (public/studio-app/brands/), so nothing has to be uploaded to storage;
 * StudioStorage::assetUrl() serves such a path as a plain file.
 *
 * Only a theme without a logo gets it: one uploaded in Studio settings stays.
 */
return new class extends Migration
{
    public const LOGO = 'studio-app/brands/anee-logo-white.webp';

    public function up(): void
    {
        if (! Schema::hasTable('studio_themes')) {
            return;
        }
        $row = DB::table('studio_themes')->where('themeKey', 'anee')->first();
        if (! $row || ! empty($row->logoPath)) {
            return;
        }
        $style = json_decode((string) ($row->style ?? ''), true) ?: [];
        $style['showLogo'] = true;
        DB::table('studio_themes')->where('id', $row->id)->update([
            'logoPath' => self::LOGO,
            'style' => json_encode($style, JSON_UNESCAPED_UNICODE),
            'updated_at' => now('Asia/Manila')->format('Y-m-d H:i:s'),
        ]);
    }

    public function down(): void
    {
        DB::table('studio_themes')->where('themeKey', 'anee')->where('logoPath', self::LOGO)->update(['logoPath' => null]);
    }
};
