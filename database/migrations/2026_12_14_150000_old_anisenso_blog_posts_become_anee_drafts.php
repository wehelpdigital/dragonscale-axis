<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The old anisenso.com blog (as_blogs) moves into anee.io's blog
 * (as_site_pages, section "blog", the "Latest in Agriculture" pages), as
 * DRAFTS, on 2026-12-14, when DS AXIS dropped its old Website > Blog page.
 *
 * - Nothing goes live: every post comes in as a draft. Someone reads it in
 *   DS AXIS > anee.io > Website pages (the "Drafts" chip; each says "edited
 *   by Imported from the old blog") and publishes it from the builder.
 * - The 22 made-up posts the old demo seeders wrote are left out.
 * - A post whose address or title anee.io's blog already has is left out,
 *   so running this again adds nothing.
 * - The brand becomes "anee.io" in the words (Ani-Senso, Ani-Senso Academy,
 *   anisenso.com); links keep their addresses.
 * - The old dates stay (publishedAt, created_at, updated_at).
 * - The old HTML becomes the builder's blocks: headings, paragraphs (bold
 *   and web links kept), lists, quotes, tables, pictures, dividers.
 * - Nothing is deleted: as_blogs keeps every row.
 *
 * The old Website > Pages (as_website_pages) holds only the seeded
 * "Homepage" placeholder, and old testimonials (as_testimonials) cannot be
 * added to anee.io's landing page without showing at once, so neither is
 * copied. The counts go to the log.
 */
return new class extends Migration
{
    /** Shown in Website pages as "edited by ...", to find the imported drafts. */
    private const MARK = 'Imported from the old blog';

    /** The posts the old demo seeders (AsBlogSeeder, AsBlogAdditionalSeeder) made up. */
    private const DEMO_TITLES = [
        '10 Essential Rice Farming Tips for Higher Yields in the Philippines',
        'Success Story: How Juan Dela Cruz Tripled His Farm Income Using Modern Techniques',
        'Complete Guide to Organic Vegetable Farming for Beginners',
        'Understanding Soil Health: The Foundation of Successful Farming',
        'New Ani-Senso Course: Advanced Crop Management Techniques',
        'Upcoming Farmers Summit 2026: Registration Now Open',
        'Ani-Senso Launches New Mobile App for Filipino Farmers',
        'Government Announces ₱5 Billion Subsidy Program for Small-Scale Farmers',
        'Important: Updated Guidelines for Organic Certification 2026',
        'Platform Maintenance Notice: March 25-26, 2026',
        'Water Conservation Techniques Every Filipino Farmer Should Know',
        'Pest Identification Guide: 15 Common Pests in Philippine Farms',
        "Maximizing Yields with Companion Planting: A Filipino Farmer's Guide",
        "From Backyard Garden to Commercial Farm: Maria Santos' Inspiring Journey",
        'Youth in Agriculture: How 22-Year-Old Mark Reyes Built a Tech-Powered Farm',
        'Step-by-Step: Building Your First Greenhouse on a Budget',
        'Complete Mushroom Cultivation Guide for Philippine Climate',
        'Starting a Small-Scale Poultry Business: From 50 Chickens to Profit',
        'Introducing Ani-Senso Premium: Enhanced Learning Experience',
        'New Feature: AI-Powered Crop Disease Detection Tool',
        'Free Webinar: Introduction to Aquaponics for Beginners',
        'Regional Farm Tour: Discover Organic Farms in Laguna',
    ];

    /** Where this app's own pictures are served from (anee.io reads them there). */
    private string $base = '';

    public function up(): void
    {
        if (! Schema::hasTable('as_blogs') || ! Schema::hasTable('as_site_pages')) {
            return;
        }

        $this->base = rtrim((string) (config('anisystem.media_base') ?: config('app.url')), '/');
        $counts = ['imported' => 0, 'demo' => 0, 'alreadyThere' => 0, 'empty' => 0, 'picturesLeftOut' => 0];

        $demo = array_map(fn ($t) => $this->norm($t), self::DEMO_TITLES);
        $slugs = DB::table('as_site_pages')->where('section', 'blog')->pluck('slug')->map(fn ($s) => (string) $s)->all();
        $slugs = array_fill_keys($slugs, true);
        $titles = DB::table('as_site_pages')->where('section', 'blog')->pluck('title')->map(fn ($t) => $this->norm((string) $t))->all();
        $titles = array_fill_keys($titles, true);

        $posts = DB::table('as_blogs')->where('deleteStatus', 'active')->orderBy('id')->get();
        foreach ($posts as $b) {
            $oldTitle = trim((string) $b->blogTitle);
            if ($oldTitle === '' || in_array($this->norm($oldTitle), $demo, true)) {
                $counts[$oldTitle === '' ? 'empty' : 'demo']++;
                continue;
            }

            $title = mb_substr($this->brand($oldTitle), 0, 200);
            $slug = $this->slug((string) $b->blogSlug, $title);
            if (isset($slugs[$slug]) || isset($titles[$this->norm($title)]) || isset($titles[$this->norm($oldTitle)])) {
                $counts['alreadyThere']++;
                continue;
            }

            $excerpt = $this->plain((string) $b->blogExcerpt);
            $dropped = 0;
            $blocks = $this->blocks((string) $b->blogContent, $dropped);
            if ($blocks === [] && $excerpt !== '') {
                $blocks = [['type' => 'text', 'text' => $excerpt]];
            }
            if ($blocks === []) {
                $counts['empty']++;
                continue;
            }

            $hero = null;
            if (trim((string) $b->blogFeaturedImage) !== '') {
                $src = $this->picture((string) $b->blogFeaturedImage);
                $src === null ? $dropped++ : $hero = ['src' => mb_substr($src, 0, 500), 'alt' => mb_substr($title, 0, 250), 'credit' => ''];
            }
            $counts['picturesLeftOut'] += $dropped;

            $keywords = array_values(array_unique(array_filter(array_map(
                fn ($k) => mb_substr($this->brand(trim($k)), 0, 120),
                explode(',', (string) $b->metaKeywords)
            ), 'strlen')));

            $now = now();
            DB::table('as_site_pages')->insert([
                'section' => 'blog',
                'slug' => $slug,
                'lang' => 'en',
                'category' => mb_substr($this->brand(trim((string) $b->blogCategory)), 0, 60) ?: null,
                'title' => $title,
                'metaTitle' => mb_substr($this->brand(trim((string) ($b->metaTitle ?: $oldTitle))), 0, 120),
                'metaDescription' => mb_substr($this->plain((string) ($b->metaDescription ?: $b->blogExcerpt)), 0, 320) ?: null,
                'focusKeyword' => mb_substr($this->brand(trim((string) ($b->focusKeyword ?? ''))), 0, 120) ?: null,
                'keywords' => json_encode(array_slice($keywords, 0, 20), JSON_UNESCAPED_UNICODE),
                'excerpt' => $excerpt !== '' ? $excerpt : null,
                'heroImage' => $hero ? json_encode($hero, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'blocks' => json_encode($blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status' => 'draft',
                'sortOrder' => 999,
                'publishedAt' => $b->publishedAt,
                'editedAt' => $now,
                'editedBy' => self::MARK,
                'deleteStatus' => 1,
                'created_at' => $b->created_at ?? $now,
                'updated_at' => $b->updated_at ?? $now,
            ]);
            $slugs[$slug] = true;
            $titles[$this->norm($title)] = true;
            $counts['imported']++;
        }

        $counts['oldPostsRead'] = $posts->count();
        if (Schema::hasTable('as_website_pages')) {
            // Only real pages would have been worth a look; the seeded "Homepage" placeholder is not one.
            $counts['oldWebsitePagesNotCopied'] = DB::table('as_website_pages')->where('deleteStatus', 'active')
                ->where('pageSlug', '!=', 'home')->count();
        }
        if (Schema::hasTable('as_testimonials')) {
            $counts['oldTestimonialsNotCopied'] = DB::table('as_testimonials')->count();
        }
        Log::info('Old anisenso.com blog copied into anee.io as drafts (Website pages > Drafts)', $counts);
    }

    public function down(): void
    {
        // Nothing: the drafts may have been edited or published by then. Remove any in Website pages.
    }

    // ---------------------------------------------------------------------

    /** The brand, as it is written now. Addresses in links are left alone. */
    private function brand(string $s): string
    {
        $s = preg_replace('/\b(?:https?:\/\/)?(?:www\.)?anisenso\.com\b(?!\/)/i', 'anee.io', $s) ?? $s;

        return preg_replace('/\bAni[\s-]?Senso(?:\s+Academy)?\b(?!\.com)/iu', 'anee.io', $s) ?? $s;
    }

    /** Text from a bit of HTML, one line, brand fixed. */
    private function plain(string $html): string
    {
        $t = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim($this->brand(preg_replace('/\s+/u', ' ', $t) ?? $t));
    }

    /** For comparing titles: lowercase, plain quotes, single spaces. */
    private function norm(string $t): string
    {
        $t = str_replace(['’', '‘', '“', '”'], ["'", "'", '"', '"'], $t);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $t) ?? $t));
    }

    /** The old address, in anee.io's form (small letters, numbers, single dashes, up to 120). */
    private function slug(string $old, string $title): string
    {
        $s = Str::slug(preg_replace('/ani-?senso/i', 'anee-io', $old) ?? $old) ?: Str::slug($title);

        return trim(mb_substr($s ?: 'old-blog-post', 0, 120), '-');
    }

    /**
     * A picture's address anee.io can load, or null. A path on this app (or on
     * a local copy of it) is used only when the file is really here.
     */
    private function picture(string $src): ?string
    {
        $src = trim($src);
        if ($src === '' || str_starts_with($src, 'data:')) {
            return null;
        }
        if (str_starts_with($src, '//')) {
            return 'https:' . $src;
        }
        if (preg_match('#^https?://#i', $src)) {
            $host = strtolower((string) parse_url($src, PHP_URL_HOST));
            if (! in_array($host, ['localhost', '127.0.0.1'], true) && ! str_ends_with($host, '.test')) {
                return $src;
            }
            $src = (string) parse_url($src, PHP_URL_PATH);
        }
        $path = ltrim($src, '/');
        if ($path === '' || str_contains($path, '..') || ! is_file(public_path($path))) {
            return null;
        }

        return $this->base . '/' . $path;
    }

    // ---- HTML to the builder's blocks -----------------------------------

    private function blocks(string $html, int &$dropped): array
    {
        $html = trim($html);
        if ($html === '') {
            return [];
        }
        if ($html === strip_tags($html)) {
            $paras = array_values(array_filter(array_map(
                fn ($p) => trim($this->brand(preg_replace('/\s+/u', ' ', $p) ?? $p)),
                preg_split('/\n\s*\n/', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: []
            ), 'strlen'));

            return $paras ? [['type' => 'text', 'text' => implode("\n\n", $paras)]] : [];
        }

        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body><div id="old-blog-root">' . $html . '</div></body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('old-blog-root');
        if (! $root) {
            return [];
        }

        $out = [];
        $paras = [];
        $this->walk($root, $out, $paras, $dropped);
        $this->flush($out, $paras);

        return array_slice($out, 0, 200);
    }

    private function flush(array &$out, array &$paras): void
    {
        if ($paras) {
            $out[] = ['type' => 'text', 'text' => mb_substr(implode("\n\n", $paras), 0, 20000)];
            $paras = [];
        }
    }

    /** Elements that start a new block; everything else is words inside one. */
    private const BLOCK_TAGS = [
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'li', 'dt', 'dd', 'pre', 'ul', 'ol', 'blockquote', 'table',
        'figure', 'hr', 'iframe', 'script', 'style', 'noscript', 'form', 'button', 'input', 'select', 'textarea',
        'svg', 'video', 'audio', 'nav', 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'center', 'dl',
    ];

    private function walk(\DOMNode $node, array &$out, array &$paras, int &$dropped): void
    {
        // Words between blocks (text, <strong>, <a>, <span>...) are one paragraph together.
        $run = '';
        $end = function () use (&$run, &$paras) {
            if (($t = $this->tidy($run)) !== '') {
                $paras[] = $t;
            }
            $run = '';
        };

        foreach ($node->childNodes as $c) {
            if ($c instanceof \DOMText) {
                $run .= $this->piece($c);
                continue;
            }
            if (! $c instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($c->tagName);
            if (! in_array($tag, self::BLOCK_TAGS, true)) {
                $run .= $this->piece($c);
                if ($tag === 'img' || $c->getElementsByTagName('img')->length) {
                    $end();
                    $this->images($c, $out, $paras, $dropped);
                }
                continue;
            }
            $end();

            switch ($tag) {
                case 'h1':
                case 'h2':
                case 'h3':
                case 'h4':
                case 'h5':
                case 'h6':
                    $this->flush($out, $paras);
                    if (($t = $this->plain($c->textContent)) !== '') {
                        $out[] = ['type' => 'heading', 'level' => in_array($tag, ['h1', 'h2'], true) ? 2 : 3, 'text' => mb_substr($t, 0, 250)];
                    }
                    break;
                case 'p':
                case 'li':
                case 'dt':
                case 'dd':
                    if (($t = $this->inline($c)) !== '') {
                        $paras[] = $t;
                    }
                    $this->images($c, $out, $paras, $dropped);
                    break;
                case 'pre':
                    if (($t = $this->plain($c->textContent)) !== '') {
                        $paras[] = $t;
                    }
                    break;
                case 'ul':
                case 'ol':
                    $this->flush($out, $paras);
                    $items = [];
                    foreach ($c->childNodes as $li) {
                        if ($li instanceof \DOMElement && strtolower($li->tagName) === 'li' && ($t = $this->inline($li)) !== '') {
                            $items[] = mb_substr($t, 0, 2000);
                        }
                    }
                    if ($items) {
                        $out[] = ['type' => 'list', 'ordered' => $tag === 'ol', 'items' => $items];
                    }
                    break;
                case 'blockquote':
                    $this->flush($out, $paras);
                    if (($t = $this->plain($c->textContent)) !== '') {
                        $out[] = ['type' => 'quote', 'text' => mb_substr($t, 0, 2000), 'cite' => ''];
                    }
                    break;
                case 'table':
                    $this->flush($out, $paras);
                    $rows = [];
                    foreach ($c->getElementsByTagName('tr') as $tr) {
                        $cells = [];
                        foreach ($tr->childNodes as $td) {
                            if ($td instanceof \DOMElement && in_array(strtolower($td->tagName), ['td', 'th'], true)) {
                                $cells[] = mb_substr($this->plain($td->textContent), 0, 500);
                            }
                        }
                        if ($cells) {
                            $rows[] = $cells;
                        }
                    }
                    if ($rows) {
                        $out[] = ['type' => 'table', 'caption' => '', 'rows' => $rows];
                    }
                    break;
                case 'figure':
                    $this->images($c, $out, $paras, $dropped);
                    break;
                case 'hr':
                    $this->flush($out, $paras);
                    $out[] = ['type' => 'divider'];
                    break;
                case 'iframe':
                    // An embedded video: kept as a link to it, for whoever reviews the draft.
                    $src = trim($c->getAttribute('src'));
                    if (str_starts_with($src, '//')) {
                        $src = 'https:' . $src;
                    }
                    if (preg_match('#^https?://[^\s()]+$#i', $src)) {
                        $paras[] = '[Watch the video](' . $src . ')';
                    }
                    break;
                case 'div':
                case 'section':
                case 'article':
                case 'main':
                case 'header':
                case 'footer':
                case 'aside':
                case 'center':
                case 'dl':
                    $this->walk($c, $out, $paras, $dropped);
                    break;
                default:
                    // Scripts, styles, forms, players, menus: nothing a reader needs.
                    break;
            }
        }
        $end();
    }

    /** The pictures inside (or being) an element, each a picture block. */
    private function images(\DOMElement $el, array &$out, array &$paras, int &$dropped): void
    {
        $tag = strtolower($el->tagName);
        $imgs = $tag === 'img' ? [$el] : iterator_to_array($el->getElementsByTagName('img'));
        if (! $imgs) {
            return;
        }
        $caption = '';
        if ($tag === 'figure') {
            foreach ($el->getElementsByTagName('figcaption') as $fc) {
                $caption = $this->plain($fc->textContent);
            }
        }
        $this->flush($out, $paras);
        foreach ($imgs as $img) {
            $src = $this->picture((string) $img->getAttribute('src'));
            if ($src === null) {
                $dropped++;
                continue;
            }
            $out[] = ['type' => 'image', 'src' => mb_substr($src, 0, 500),
                'alt' => mb_substr($this->plain((string) $img->getAttribute('alt')), 0, 250),
                'caption' => mb_substr($caption, 0, 400)];
        }
    }

    /** An element's words, with **bold** and [web links](https://...) the way anee.io writes them. */
    private function inline(\DOMNode $node): string
    {
        return $this->tidy($this->inner($node));
    }

    private function inner(\DOMNode $node): string
    {
        $s = '';
        foreach ($node->childNodes as $c) {
            $s .= $this->piece($c);
        }

        return $s;
    }

    /** One node as words: spacing kept, so the pieces join as they read. */
    private function piece(\DOMNode $c): string
    {
        if ($c instanceof \DOMText) {
            return $this->brand(preg_replace('/\s+/u', ' ', $c->textContent) ?? '');
        }
        if (! $c instanceof \DOMElement) {
            return '';
        }
        $tag = strtolower($c->tagName);
        if (in_array($tag, ['img', 'script', 'style', 'figcaption'], true)) {
            return '';
        }
        if ($tag === 'br') {
            return ' ';
        }
        $raw = $this->inner($c);
        $core = trim(preg_replace('/\s+/u', ' ', $raw) ?? $raw);
        if ($core === '') {
            return $raw;
        }
        $lead = preg_match('/^\s/u', $raw) ? ' ' : '';
        $tail = preg_match('/\s$/u', $raw) ? ' ' : '';
        if (in_array($tag, ['strong', 'b'], true) && ! str_contains($core, '**')) {
            return $lead . '**' . $core . '**' . $tail;
        }
        if ($tag === 'a') {
            $href = trim($c->getAttribute('href'));
            if (preg_match('#^https?://[^\s()]+$#i', $href) && ! str_contains($core, '](')) {
                return $lead . '[' . str_replace(['[', ']'], '', $core) . '](' . $href . ')' . $tail;
            }
        }

        return $raw;
    }

    /** One line: single spaces, none before a full stop or comma. */
    private function tidy(string $s): string
    {
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;

        return trim(preg_replace('/ ([.,;:!?])/u', '$1', $s) ?? $s);
    }
};
