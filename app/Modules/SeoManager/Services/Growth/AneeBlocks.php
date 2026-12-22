<?php

namespace App\Modules\SeoManager\Services\Growth;

use App\Modules\SeoManager\Models\SeoSite;

/**
 * An article in anee.io's page shape (as_site_pages: excerpt + blocks, the fields AneePages saves), for
 * when anee.io's own writer cannot be used. Its texts are Markdown with links and bold, as anee.io draws
 * them; lists, tables, steps, questions and sources become their own blocks.
 */
final class AneeBlocks
{
    public static function fromArticle(array $a, SeoSite $site, string $section = 'blog'): array
    {
        $blocks = [];
        if ($a['takeaways']) {
            $blocks[] = ['type' => 'callout', 'tone' => 'info', 'title' => 'Key points', 'text' => implode("\n", array_map(fn ($t) => '- ' . $t, $a['takeaways']))];
        }
        $hero = null;
        foreach ($a['sections'] as $n => $s) {
            if ($s['heading'] !== '') {
                $blocks[] = ['type' => 'heading', 'level' => $s['level'], 'text' => mb_substr($s['heading'], 0, 250)];
            }
            $blocks = array_merge($blocks, self::body($s['body']));
            if ($a['steps'] && $a['stepsAfter'] === $n) {
                $blocks[] = self::steps($a);
            }
            foreach ($a['images'] as $im) {
                if ($im['after'] === $n && $im['src'] !== '') {
                    if (!$hero) {
                        $hero = ['src' => $im['src'], 'alt' => $im['alt'], 'credit' => ''];
                        continue;   // the first picture is the page's main picture
                    }
                    $blocks[] = ['type' => 'image', 'src' => $im['src'], 'alt' => mb_substr($im['alt'], 0, 250), 'caption' => mb_substr($im['caption'], 0, 400)];
                }
            }
        }
        if ($a['steps'] && $a['stepsAfter'] >= count($a['sections'])) {
            $blocks[] = self::steps($a);
        }
        // 2026-12-23 (Promote): the call to action that names the anee.io tool
        if (($a['cta']['title'] ?? '') !== '') {
            $blocks[] = ['type' => 'cta', 'title' => mb_substr($a['cta']['title'], 0, 200), 'text' => mb_substr($a['cta']['text'], 0, 1000), 'label' => $a['cta']['label'] ?: 'Start now', 'url' => '/signup'];
        }
        if ($a['faq']) {
            $blocks[] = ['type' => 'heading', 'level' => 2, 'text' => 'Frequently asked questions'];
            $blocks[] = ['type' => 'faq', 'items' => array_map(fn ($f) => ['q' => mb_substr($f['q'], 0, 300), 'a' => mb_substr($f['a'], 0, 4000)], $a['faq'])];
        }
        if ($a['sources']) {
            $blocks[] = ['type' => 'sources', 'items' => array_map(fn ($s) => ['label' => mb_substr($s['title'], 0, 250), 'url' => $s['url']], $a['sources'])];
        }

        return [
            'section' => $section, 'slug' => $a['slug'], 'lang' => 'en', 'category' => mb_substr($a['category'], 0, 60) ?: null, 'title' => mb_substr($a['title'], 0, 200),
            'metaTitle' => mb_substr($a['metaTitle'], 0, 120), 'metaDescription' => mb_substr($a['metaDescription'], 0, 320), 'focusKeyword' => mb_substr($a['focusKeyword'], 0, 120),
            'keywords' => array_values(array_unique(array_merge([$a['focusKeyword']], $a['synonyms']))), 'excerpt' => $a['excerpt'], 'heroImage' => $hero, 'blocks' => $blocks,
        ];
    }

    private static function steps(array $a): array
    {
        return ['type' => 'steps', 'items' => array_map(fn ($s) => ['title' => mb_substr($s['name'], 0, 200), 'text' => mb_substr($s['text'], 0, 4000)], $a['steps'])];
    }

    /** Markdown paragraphs, lists and tables as anee.io blocks. */
    public static function body(string $md): array
    {
        $out = [];
        $text = [];
        $flush = function () use (&$text, &$out) {
            if ($text) {
                $out[] = ['type' => 'text', 'text' => implode("\n\n", $text)];
                $text = [];
            }
        };
        foreach (preg_split('/\n\s*\n/', trim($md)) as $chunk) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $chunk)), 'strlen'));
            if (!$lines) {
                continue;
            }
            if (count(array_filter($lines, fn ($l) => preg_match('/^[-*+]\s+/', $l))) === count($lines)) {
                $flush();
                $out[] = ['type' => 'list', 'ordered' => false, 'items' => array_map(fn ($l) => mb_substr(preg_replace('/^[-*+]\s+/', '', $l), 0, 2000), $lines)];
            } elseif (count(array_filter($lines, fn ($l) => preg_match('/^\d+[.)]\s+/', $l))) === count($lines)) {
                $flush();
                $out[] = ['type' => 'list', 'ordered' => true, 'items' => array_map(fn ($l) => mb_substr(preg_replace('/^\d+[.)]\s+/', '', $l), 0, 2000), $lines)];
            } elseif (count(array_filter($lines, fn ($l) => str_starts_with($l, '|'))) === count($lines)) {
                $flush();
                $rows = [];
                foreach ($lines as $l) {
                    if (preg_match('/^\|[\s:|-]+\|?$/', $l)) {
                        continue;   // the line under the header
                    }
                    $rows[] = array_map(fn ($c) => mb_substr(trim($c), 0, 500), explode('|', trim($l, '| ')));
                }
                if ($rows) {
                    $out[] = ['type' => 'table', 'caption' => '', 'rows' => $rows];
                }
            } else {
                $text[] = implode(' ', $lines);
            }
        }
        $flush();

        return $out;
    }
}
