<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio: the anee.io theme takes anee.io's own look. Its trivia cards
 * become the site's dark "glass" cards (style card = glass), its fonts the
 * site's (Instrument Sans headings, Nunito Sans text), and its colours the
 * site's green #4a7c2a, yellow #f5c518 and card tint #1a2812.
 *
 * Only what is still as first seeded changes: colours or fonts someone
 * already set in Studio settings are kept.
 */
return new class extends Migration
{
    private const SEEDED_COLORS = [
        'primary' => '#15803d', 'accent' => '#facc15', 'text' => '#ffffff', 'card' => '#ffffff',
        'cardText' => '#14281d', 'label' => '#15803d', 'labelText' => '#ffffff', 'stroke' => '#0b3d1f',
    ];

    private const ANEE_COLORS = [
        'primary' => '#4a7c2a', 'accent' => '#f5c518', 'text' => '#ffffff', 'card' => '#ffffff',
        'cardText' => '#14281d', 'label' => '#4a7c2a', 'labelText' => '#ffffff', 'stroke' => '#1a2812',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('studio_themes')) {
            return;
        }
        $row = DB::table('studio_themes')->where('themeKey', 'anee')->first();
        if (! $row) {
            return;
        }
        $colors = json_decode((string) ($row->colors ?? ''), true) ?: [];
        $style = json_decode((string) ($row->style ?? ''), true) ?: [];
        $update = [];

        // == compares the pairs, whatever their order
        if ($colors == self::SEEDED_COLORS) {
            $update['colors'] = json_encode(self::ANEE_COLORS);
        }
        if ($row->headingFont === 'Poppins' && $row->bodyFont === 'Poppins') {
            $update['headingFont'] = 'Instrument Sans';
            $update['bodyFont'] = 'Nunito Sans';
        }
        // no theme had a card look before this, so none was chosen yet
        if (! isset($style['card'])) {
            $style['card'] = 'glass';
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
