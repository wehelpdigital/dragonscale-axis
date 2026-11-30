<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio: the Salpakan Tactics! theme takes the game's own look (its logo
 * and in-game screens). Its trivia cards become the "game" cards (style
 * card = arcade): a white sticker card with a thick navy outline and block
 * shadow, a pink ribbon label, gold outlined highlights, a yellow clash
 * banner for the answer and a chunky progress bar. They show the game's
 * shield and star (public/studio-app/brands/sal-emblem.png, redrawn from the
 * logo) before the ribbon. Fonts are Lilita One and Fredoka (the studio's).
 * Colours come from the logo: navy #1c1832, shield blue #3c77e5, gold
 * #ffbe1a and ribbon pink #fe5a94.
 *
 * Only what is still as first seeded changes: colours, fonts or a logo
 * someone already set in Studio settings are kept.
 */
return new class extends Migration
{
    private const SEEDED_COLORS = [
        'primary' => '#4d5d2a', 'accent' => '#d4a017', 'text' => '#fff8e1', 'card' => '#f4ecd2',
        'cardText' => '#232b10', 'label' => '#4d5d2a', 'labelText' => '#f7d774', 'stroke' => '#1c230b',
    ];

    private const GAME_COLORS = [
        'primary' => '#3c77e5', 'accent' => '#ffbe1a', 'text' => '#ffffff', 'card' => '#ffffff',
        'cardText' => '#1c1832', 'label' => '#fe5a94', 'labelText' => '#ffffff', 'stroke' => '#1c1832',
    ];

    public const EMBLEM = 'studio-app/brands/sal-emblem.png';

    public function up(): void
    {
        if (! Schema::hasTable('studio_themes')) {
            return;
        }
        $row = DB::table('studio_themes')->where('themeKey', 'salpakan')->first();
        if (! $row) {
            return;
        }
        $colors = json_decode((string) ($row->colors ?? ''), true) ?: [];
        $style = json_decode((string) ($row->style ?? ''), true) ?: [];
        $update = [];

        // == compares the pairs, whatever their order
        if ($colors == self::SEEDED_COLORS) {
            $update['colors'] = json_encode(self::GAME_COLORS);
        }
        if ($row->headingFont === 'Black Ops One' && $row->bodyFont === 'Oswald') {
            $update['headingFont'] = 'Lilita One';
            $update['bodyFont'] = 'Fredoka';
        }
        if ((int) $row->radius === 10) {
            $update['radius'] = 18;
        }
        $styleChanged = false;
        // no theme had the game look before this, so a missing card look was never chosen
        if (! isset($style['card'])) {
            $style['card'] = 'arcade';
            if ((float) ($style['cardOpacity'] ?? 1) === 0.97) {
                $style['cardOpacity'] = 1;
            }
            $styleChanged = true;
        }
        if (empty($row->logoPath)) {
            $update['logoPath'] = self::EMBLEM;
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
