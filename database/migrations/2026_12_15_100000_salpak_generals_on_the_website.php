<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Games > Website: the game was renamed from "Salpakan Tactics!" to
 * "Salpak Generals!" on 2026-12-15. Its entry on the studio website takes
 * the new name in every line (features and captions too) and the address
 * /games/salpak-generals (the website answers the old address with a 301).
 * The summary's opening becomes "The classic board game of hidden ranks,
 * rebuilt in bright 3D." in place of "The Filipino battlefield classic,
 * rebuilt as a bright 3D board game."
 *
 * Only words still as they were change: anything else typed in Games >
 * Website is kept. "Salpakan" on its own (the classic game's name) stays.
 */
return new class extends Migration
{
    private const OLD_NAME = 'Salpakan Tactics';

    private const NEW_NAME = 'Salpak Generals';

    private const OLD_SLUG = 'salpakan-tactics';

    private const NEW_SLUG = 'salpak-generals';

    private const OLD_OPENING = 'The Filipino battlefield classic, rebuilt as a bright 3D board game.';

    private const NEW_OPENING = 'The classic board game of hidden ranks, rebuilt in bright 3D.';

    public function up(): void
    {
        if (! Schema::hasTable('games_site_games')) {
            return;
        }
        $row = DB::table('games_site_games')->where('gameKey', 'salpakan')->where('delete_status', 'active')->first();
        if (! $row) {
            return;
        }

        $update = [];
        // features and screenshots are JSON text; neither name has a character JSON escapes
        foreach (['name', 'tagline', 'summary', 'description', 'features', 'screenshots'] as $column) {
            $text = $row->{$column} ?? null;
            if (! is_string($text) || $text === '') {
                continue;
            }
            $new = str_replace([self::OLD_OPENING, self::OLD_NAME], [self::NEW_OPENING, self::NEW_NAME], $text);
            if ($new !== $text) {
                $update[$column] = $new;
            }
        }
        if ($row->slug === self::OLD_SLUG && ! DB::table('games_site_games')->where('slug', self::NEW_SLUG)->exists()) {
            $update['slug'] = self::NEW_SLUG;
        }

        if ($update) {
            $update['updated_at'] = now('Asia/Manila')->format('Y-m-d H:i:s');
            DB::table('games_site_games')->where('id', $row->id)->update($update);
        }
    }

    public function down(): void
    {
        // Words, not a structure: going back leaves the entry as it is.
    }
};
