<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio: the John Tugare theme takes the look of John Tugare's site
 * (johntugare-production-jbfjtd.laravel.cloud). Its trivia cards become the
 * site's "clean" cards (style card = pro): a white card with a thin line and
 * the site's yellow progress line along the top, a gold-dash eyebrow, yellow
 * to orange highlights, and the site's paper plane
 * (public/studio-app/brands/jt-plane.png) flying in before the label. The
 * font is the site's Raleway. The colours are its sun yellow #f1c40f, orange
 * #f7871d and navy ink #141629.
 *
 * Only what is still as first seeded changes: colours, fonts or a logo
 * someone already set in Studio settings are kept.
 */
return new class extends Migration
{
    private const SEEDED_COLORS = [
        'primary' => '#0f2a4a', 'accent' => '#c9a227', 'text' => '#ffffff', 'card' => '#ffffff',
        'cardText' => '#0f2a4a', 'label' => '#0f2a4a', 'labelText' => '#ffffff', 'stroke' => '#081a30',
    ];

    private const SITE_COLORS = [
        'primary' => '#f1c40f', 'accent' => '#f7871d', 'text' => '#ffffff', 'card' => '#ffffff',
        'cardText' => '#141629', 'label' => '#f1c40f', 'labelText' => '#141629', 'stroke' => '#0b0d1a',
    ];

    public const PLANE = 'studio-app/brands/jt-plane.png';

    public function up(): void
    {
        if (! Schema::hasTable('studio_themes')) {
            return;
        }
        $row = DB::table('studio_themes')->where('themeKey', 'johntugare')->first();
        if (! $row) {
            return;
        }
        $colors = json_decode((string) ($row->colors ?? ''), true) ?: [];
        $style = json_decode((string) ($row->style ?? ''), true) ?: [];
        $update = [];

        // == compares the pairs, whatever their order
        if ($colors == self::SEEDED_COLORS) {
            $update['colors'] = json_encode(self::SITE_COLORS);
        }
        if ($row->headingFont === 'Montserrat' && $row->bodyFont === 'Inter') {
            $update['headingFont'] = 'Raleway';
            $update['bodyFont'] = 'Raleway';
        }
        if ((int) $row->radius === 14) {
            $update['radius'] = 16;
        }
        $styleChanged = false;
        // no theme had the clean look before this, so a missing card look was never chosen
        if (! isset($style['card'])) {
            $style['card'] = 'pro';
            if ((float) ($style['cardOpacity'] ?? 1) === 0.97) {
                $style['cardOpacity'] = 1;
            }
            $styleChanged = true;
        }
        if (empty($row->logoPath)) {
            $update['logoPath'] = self::PLANE;
            $style['showLogo'] = true;
            $styleChanged = true;
        }
        if ($styleChanged) {
            $update['style'] = json_encode($style, JSON_UNESCAPED_UNICODE);
        }
        if ($update) {
            $update['updated_at'] = now('Asia/Manila')->format('Y-m-d H:i:s');
            DB::table('studio_themes')->where('id', $row->id)->update($update);
        }
    }

    public function down(): void
    {
        // A look, not a structure: going back leaves the theme as it is.
    }
};
