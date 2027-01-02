<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2027-01-02, the owner: "add a new company in the marketing settings facebook and studio whereas there are
 * company selections and add touristguide for that, create templates for the studio and post libraries as
 * well just like the others but more trivia and international from the touristguide.ph site itself", and
 * the Veterinary Dentistry module's Group Poster ("auto post or schedule a post to an FB group").
 *
 *   - the Post library's "Trivia" pillar (pillarKey trivia, code tri): a surprising, true fact a post;
 *   - TouristGuide.ph (brandKey touristguideph): its own look from the site's brand (sea blue, sunset
 *     orange, sun gold; Plus Jakarta Sans; the pin mark with the sunset and the palm island):
 *       public/studio-app/brands/tg-mark.png        the pin mark
 *       public/studio-app/brands/tg-logo.png        mark + "TouristGuide.ph", for light pages
 *       public/studio-app/brands/tg-logo-white.png  the same for dark pages
 *     posting to its Facebook Page, Instagram, YouTube, TikTok, Pinterest and LinkedIn (the admin's profile);
 *     its ready-made posts are database/data/studio-library/touristguideph (for international travellers,
 *     more trivia) and its trivia cards database/data/studio-trivia/touristguideph.json;
 *   - Veterinary Dentistry (brandKey vetdentistry, config vetdentistry.company.key): a plain look for now
 *     (its designs follow once the owner's earlier post images are in), posting in its Facebook groups
 *     (fbgroup, through the Sharer extension 1.22.0) and on its Facebook Page.
 *
 * Added once: a pillar, company or theme with the same key is left as it is (a company of that key made by
 * hand in Studio > Settings keeps its own settings, and gets the look only when it has none).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_themes') || ! Schema::hasTable('studio_brands')) {
            return;
        }
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');

        if (Schema::hasTable('studio_post_pillars') && ! DB::table('studio_post_pillars')->where('pillarKey', 'trivia')->exists()) {
            DB::table('studio_post_pillars')->insert([
                'pillarKey' => 'trivia',
                'name' => 'Trivia',
                'description' => 'One surprising, true fact a post: a "did you know?" people stop to read and share.',
                'icon' => 'bx-bulb',
                'color' => '#20c997',
                'sortOrder' => (int) DB::table('studio_post_pillars')->max('sortOrder') + 1,
                'delete_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->company($now, [
            'themeKey' => 'touristguide',
            'themeName' => 'TouristGuide.ph',
            'colors' => [
                'primary' => '#ffc857', 'accent' => '#f26b47', 'text' => '#ffffff', 'card' => '#ffffff',
                'cardText' => '#0f2a44', 'label' => '#2a8fca', 'labelText' => '#ffffff', 'stroke' => '#0f4c78',
            ],
            'headingFont' => 'Plus Jakarta Sans',
            'bodyFont' => 'Inter',
            'triviaLabel' => 'PH TRAVEL TRIVIA',
            'radius' => 20,
            'logoPath' => 'studio-app/brands/tg-mark.png',
            // the clean card: white, a sea-blue progress line and label, sunset-to-gold highlights
            'style' => [
                'card' => 'pro', 'emoji' => '🌴', 'shadow' => true, 'cardOpacity' => 0.97, 'showLogo' => true,
                'longLogo' => 'studio-app/brands/tg-logo-white.png', 'longLogoOnLight' => 'studio-app/brands/tg-logo.png',
            ],
            'brandKey' => 'touristguideph',
            'name' => 'TouristGuide.ph',
            'website' => 'https://touristguide.ph',
            'description' => 'TouristGuide.ph: the Philippines travel guide for international travellers (and Filipinos abroad showing friends their country). '
                . 'Tourist spots, beaches and islands, historical sites, fiestas and festivals, food, tribes and cultures, souvenirs, resorts and restaurants '
                . 'across the 7,641 islands. Clear, warm, curious English; surprising but true facts; practical trip planning. No hype words.',
            'defaultHashtags' => '#TouristGuidePH #VisitPhilippines #TravelPhilippines',
            'platforms' => ['facebook', 'instagram', 'youtube', 'tiktok', 'pinterest', 'linkedin'],
        ]);

        $this->company($now, [
            'themeKey' => 'vetdentistry',
            'themeName' => 'Veterinary Dentistry',
            'colors' => [
                'primary' => '#0f766e', 'accent' => '#f59e0b', 'text' => '#ffffff', 'card' => '#ffffff',
                'cardText' => '#0b2b2a', 'label' => '#0f766e', 'labelText' => '#ffffff', 'stroke' => '#0b3b38',
            ],
            'headingFont' => 'Montserrat',
            'bodyFont' => 'Inter',
            'triviaLabel' => 'DENTAL TIP',
            'radius' => 16,
            'logoPath' => null,
            'style' => ['card' => 'classic', 'emoji' => '🦷', 'shadow' => true, 'cardOpacity' => 0.97, 'showLogo' => false],
            'brandKey' => (string) config('vetdentistry.company.key', 'vetdentistry'),
            'name' => (string) config('vetdentistry.company.name', 'Veterinary Dentistry'),
            'website' => null,
            'description' => 'Veterinary Dentistry: education and courses on dentistry for veterinarians and their teams. '
                . 'Posts in its Facebook groups and on its Page: cases, tips, webinars and course news, written for vets (clear, professional, practical).',
            'defaultHashtags' => '#VeterinaryDentistry #VetDentistry #VetMed',
            'platforms' => ['fbgroup', 'facebook'],
        ]);
    }

    /** One theme and its company (each only when its key is not there yet). */
    private function company(string $now, array $c): void
    {
        if (! DB::table('studio_themes')->where('themeKey', $c['themeKey'])->exists()) {
            DB::table('studio_themes')->insert([
                'themeKey' => $c['themeKey'],
                'name' => $c['themeName'],
                'colors' => json_encode($c['colors']),
                'headingFont' => $c['headingFont'],
                'bodyFont' => $c['bodyFont'],
                'triviaLabel' => $c['triviaLabel'],
                'radius' => $c['radius'],
                'logoPath' => $c['logoPath'],
                'style' => json_encode($c['style'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'sortOrder' => (int) DB::table('studio_themes')->max('sortOrder') + 1,
                'delete_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $themeId = DB::table('studio_themes')->where('themeKey', $c['themeKey'])->value('id');

        $existing = DB::table('studio_brands')->where('brandKey', $c['brandKey'])->first();
        if ($existing) {
            if (! $existing->themeId) {
                DB::table('studio_brands')->where('id', $existing->id)->update(['themeId' => $themeId, 'updated_at' => $now]);
            }

            return;
        }
        $row = [
            'brandKey' => $c['brandKey'],
            'name' => $c['name'],
            'website' => $c['website'],
            'themeId' => $themeId,
            'description' => $c['description'],
            'defaultHashtags' => $c['defaultHashtags'],
            'sortOrder' => (int) DB::table('studio_brands')->max('sortOrder') + 1,
            'delete_status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('studio_brands', 'platforms')) {
            $row['platforms'] = json_encode($c['platforms']);
        }
        DB::table('studio_brands')->insert($row);
    }

    public function down(): void
    {
        // Data, not structure: a company may have accounts and posts by then, so it is left as it is.
    }
};
