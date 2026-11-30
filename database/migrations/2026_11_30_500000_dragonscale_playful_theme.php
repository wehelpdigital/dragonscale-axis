<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio: the Dragon Scale Games theme takes dragonscalegames.digital's own
 * look. Its trivia cards become the site's "playful" cards (style card =
 * pop: a white card on a lavender ledge, a pink pill label, gradient
 * highlights), with the studio's mark, the dragon game piece
 * (public/studio-app/brands/dsg-mark.png), before the label. Fonts are the
 * site's (Lilita One display, Fredoka text). Colours are its ink #1d1640,
 * pink #ff4f86 and violet #6f4dff.
 *
 * Only what is still as first seeded changes: colours, fonts or a logo
 * someone already set in Studio settings are kept.
 */
return new class extends Migration
{
    private const SEEDED_COLORS = [
        'primary' => '#7c3aed', 'accent' => '#f97316', 'text' => '#ffffff', 'card' => '#0f0a1e',
        'cardText' => '#f5f3ff', 'label' => '#f97316', 'labelText' => '#140a00', 'stroke' => '#000000',
    ];

    private const SITE_COLORS = [
        'primary' => '#6f4dff', 'accent' => '#ff4f86', 'text' => '#ffffff', 'card' => '#ffffff',
        'cardText' => '#1d1640', 'label' => '#ff4f86', 'labelText' => '#ffffff', 'stroke' => '#1d1640',
    ];

    public const MARK = 'studio-app/brands/dsg-mark.png';

    public function up(): void
    {
        if (! Schema::hasTable('studio_themes')) {
            return;
        }
        $row = DB::table('studio_themes')->where('themeKey', 'dragonscale')->first();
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
        if ($row->headingFont === 'Russo One' && $row->bodyFont === 'Poppins') {
            $update['headingFont'] = 'Lilita One';
            $update['bodyFont'] = 'Fredoka';
        }
        if ((int) $row->radius === 18) {
            $update['radius'] = 22;
        }
        $styleChanged = false;
        // no theme had the playful look before this, so a missing card look was never chosen
        if (! isset($style['card'])) {
            $style['card'] = 'pop';
            $style['glow'] = false;       // the neon glow was the old dark card's
            if ((float) ($style['cardOpacity'] ?? 1) === 0.94) {
                $style['cardOpacity'] = 1;
            }
            $styleChanged = true;
        }
        if (empty($row->logoPath)) {
            $update['logoPath'] = self::MARK;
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
