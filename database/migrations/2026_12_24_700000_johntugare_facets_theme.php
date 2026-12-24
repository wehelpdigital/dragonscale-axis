<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio (2026-12-24): John Tugare takes the "facets dark" look of his
 * abstract backgrounds: a deep navy page (#1c2044 to #0e1023) with bright
 * faceted triangles in sun yellow #ffd84d, pink #ff7aa5, orange, violet and
 * green. His theme's trivia cards, speech bubbles and lower thirds, and the
 * Post designer's templates, draw that look (style card = facets, see
 * studio-render.js layoutTriviaFacets and studio-design.js makeKit). The
 * fonts become formal: Playfair Display for headings, Inter for the body.
 * The eyebrow reads AI INSIGHT, as his posts are now about AI, SEO, GEO and
 * digital marketing.
 *
 * Asked for by the admin, so the look changes whatever it was set to; a logo
 * of their own is kept (the paper plane is set only when there is none).
 * The company's description changes only while it is still the first seeded
 * text.
 */
return new class extends Migration
{
    private const COLORS = [
        'primary' => '#ffd84d', 'accent' => '#ff7aa5', 'text' => '#ffffff', 'card' => '#171a37',
        'cardText' => '#ffffff', 'label' => '#ffd84d', 'labelText' => '#141629', 'stroke' => '#0e1023',
    ];

    private const SEEDED_ABOUT = 'John Tugare: a professional sharing insights on business, technology and building ventures.';

    private const ABOUT = 'John Tugare: a Filipino AI solutions architect, custom AI developer and digital marketer (SEO, GEO and AIO) from Pangasinan, building for the web since 2013. Posts on AI for marketing and business, building with AI, SEO, GEO and digital marketing.';

    public const PLANE = 'studio-app/brands/jt-plane.png';

    public function up(): void
    {
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');
        if (Schema::hasTable('studio_themes')) {
            $row = DB::table('studio_themes')->where('themeKey', 'johntugare')->first();
            if ($row) {
                $style = json_decode((string) ($row->style ?? ''), true) ?: [];
                $style['card'] = 'facets';
                $style['emoji'] = '◆';
                $style['shadow'] = true;
                $style['cardOpacity'] = 1;
                $update = [
                    'colors' => json_encode(self::COLORS),
                    'headingFont' => 'Playfair Display',
                    'bodyFont' => 'Inter',
                    'triviaLabel' => 'AI INSIGHT',
                    'radius' => 18,
                    'updated_at' => $now,
                ];
                if (empty($row->logoPath)) {
                    $update['logoPath'] = self::PLANE;
                    $style['showLogo'] = true;
                }
                $update['style'] = json_encode($style, JSON_UNESCAPED_UNICODE);
                DB::table('studio_themes')->where('id', $row->id)->update($update);
            }
        }
        if (Schema::hasTable('studio_brands')) {
            DB::table('studio_brands')->where('brandKey', 'johntugare')->where('description', self::SEEDED_ABOUT)
                ->update(['description' => self::ABOUT, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        // A look, not a structure: going back leaves the theme as it is.
    }
};
