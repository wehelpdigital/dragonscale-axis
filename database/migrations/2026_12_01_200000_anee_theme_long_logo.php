<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio: anee.io's posts carry its real long logo (the two leaves and
 * "anee.io" as one picture) wherever the Post designer puts the logo with
 * the name: the white one on its dark pages and on photos, the colour one
 * on a light page. The files ship with the app (public/studio-app/brands/),
 * so nothing has to be uploaded; StudioTheme::toEditor() serves them.
 *
 * A theme that already has long logos keeps them.
 */
return new class extends Migration
{
    public const WHITE = 'studio-app/brands/anee-logo-white.png';
    public const COLOUR = 'studio-app/brands/anee-logo.png';

    public function up(): void
    {
        if (! Schema::hasTable('studio_themes')) {
            return;
        }
        $row = DB::table('studio_themes')->where('themeKey', 'anee')->first();
        if (! $row) {
            return;
        }
        $style = json_decode((string) ($row->style ?? ''), true) ?: [];
        if (! empty($style['longLogo'])) {
            return;
        }
        $style['longLogo'] = self::WHITE;
        $style['longLogoOnLight'] = $style['longLogoOnLight'] ?? self::COLOUR;
        DB::table('studio_themes')->where('id', $row->id)->update([
            'style' => json_encode($style, JSON_UNESCAPED_UNICODE),
            'updated_at' => now('Asia/Manila')->format('Y-m-d H:i:s'),
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('studio_themes')) {
            return;
        }
        $row = DB::table('studio_themes')->where('themeKey', 'anee')->first();
        if (! $row) {
            return;
        }
        $style = json_decode((string) ($row->style ?? ''), true) ?: [];
        if (($style['longLogo'] ?? null) === self::WHITE) {
            unset($style['longLogo']);
        }
        if (($style['longLogoOnLight'] ?? null) === self::COLOUR) {
            unset($style['longLogoOnLight']);
        }
        DB::table('studio_themes')->where('id', $row->id)->update(['style' => json_encode($style, JSON_UNESCAPED_UNICODE)]);
    }
};
