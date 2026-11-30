<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio: the anee.io theme's trivia logo becomes anee's bare mark (the two
 * leaves, public/studio-app/brands/anee-mark.png), drawn right before the
 * card's label. Replaces the white wordmark the previous migration set, and
 * only that: a logo uploaded in Studio settings stays.
 */
return new class extends Migration
{
    private const OLD = 'studio-app/brands/anee-logo-white.webp';

    private const MARK = 'studio-app/brands/anee-mark.png';

    public function up(): void
    {
        if (! Schema::hasTable('studio_themes')) {
            return;
        }
        DB::table('studio_themes')->where('themeKey', 'anee')->where('logoPath', self::OLD)->update([
            'logoPath' => self::MARK,
            'updated_at' => now('Asia/Manila')->format('Y-m-d H:i:s'),
        ]);
    }

    public function down(): void
    {
        // The white wordmark is no longer shipped; nothing to go back to.
    }
};
