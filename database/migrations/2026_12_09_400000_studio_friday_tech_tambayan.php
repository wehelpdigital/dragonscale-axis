<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Migrations\Migration;

/**
 * 2026-12-09, the user: "create me a company for the friday tech tambayan
 * which is more of a personal podcast i am building". A Studio company with
 * its own theme, taken from the podcast's artwork (F:\Projects 2026\Pinoy Tech
 * Tambayan): navy pages, orange highlights ("FRIDAY"), cyan accents, the video
 * call speech-bubble mark and the Montserrat wordmark.
 *
 *   public/studio-app/brands/ftt-mark.png        the mark, background cut away
 *   public/studio-app/brands/ftt-logo-white.png  mark + "FRIDAY TECH TAMBAYAN", for dark pages
 *   public/studio-app/brands/ftt-logo.png        the same for light pages
 *
 * It posts to the podcast's own Facebook Page, Instagram, YouTube and TikTok
 * (the artwork was made for those four), and to LinkedIn on the admin's own
 * profile like every company; change them in Studio > Settings.
 * Added once: a company or theme with the same key is left as it is.
 */
return new class extends Migration
{
    private const THEME = 'fridaytech';

    private const BRAND = 'fridaytechtambayan';

    public function up(): void
    {
        if (! Schema::hasTable('studio_themes') || ! Schema::hasTable('studio_brands')) {
            return;
        }
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');

        if (! DB::table('studio_themes')->where('themeKey', self::THEME)->exists()) {
            DB::table('studio_themes')->insert([
                'themeKey' => self::THEME,
                'name' => 'Friday Tech Tambayan',
                'colors' => json_encode([
                    'primary' => '#22c4ff', 'accent' => '#ff6a3a', 'text' => '#ffffff', 'card' => '#ffffff',
                    'cardText' => '#0b1426', 'label' => '#ff6a3a', 'labelText' => '#ffffff', 'stroke' => '#0b1426',
                ]),
                'headingFont' => 'Montserrat',
                'bodyFont' => 'Inter',
                'triviaLabel' => 'TECH TRIVIA',
                'radius' => 24,
                'logoPath' => 'studio-app/brands/ftt-mark.png',
                // the glass card: a dark navy card, orange eyebrow, highlights and bar
                'style' => json_encode([
                    'card' => 'glass', 'emoji' => '☕', 'shadow' => true, 'cardOpacity' => 0.96, 'showLogo' => true,
                    'longLogo' => 'studio-app/brands/ftt-logo-white.png', 'longLogoOnLight' => 'studio-app/brands/ftt-logo.png',
                ], JSON_UNESCAPED_UNICODE),
                'sortOrder' => (int) DB::table('studio_themes')->max('sortOrder') + 1,
                'delete_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (! DB::table('studio_brands')->where('brandKey', self::BRAND)->exists()) {
            $row = [
                'brandKey' => self::BRAND,
                'name' => 'Friday Tech Tambayan',
                'website' => null,
                'themeId' => DB::table('studio_themes')->where('themeKey', self::THEME)->value('id'),
                'description' => 'Friday Tech Tambayan: John Tugare\'s weekly Filipino tech podcast, an online hangout (tambayan) every Friday. '
                    . 'Relaxed kape-break talk about tech news, AI, apps, gadgets and building things online, in easy Taglish. Tagline: "We talk tech every Friday."',
                'defaultHashtags' => '#FridayTechTambayan #TechTambayan #TGIF',
                'sortOrder' => (int) DB::table('studio_brands')->max('sortOrder') + 1,
                'delete_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if (Schema::hasColumn('studio_brands', 'platforms')) {
                $row['platforms'] = json_encode(['facebook', 'instagram', 'youtube', 'tiktok', 'linkedin']);
            }
            DB::table('studio_brands')->insert($row);
        }
    }

    public function down(): void
    {
        // Data, not structure: a company may have accounts and posts by then, so it is left as it is.
    }
};
