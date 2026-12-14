<?php

namespace App\Services\Studio;

use Illuminate\Support\Collection;

/**
 * Ready-made trivia cards for the video editor's Trivia tab (2026-12-14, the
 * user: "add more theme company related text trivia templates").
 *
 * One file per company: database/data/studio-trivia/<brandKey>.json =
 * { brandKey, themeKey, topics: [{key, label, themeKey?}], items: [{key, topic,
 * body, answer?, label?, source}] }. Each card is a true, checkable fact
 * (its source says where), *word* is a highlight, and an answer (when there
 * is one) pops in a moment after the card. A topic may take another theme
 * of the company (Dragon Scale Games' Salpakan topics use the game's look).
 * Easy Taglish for anee.io, Dragon Scale Games and Friday Tech Tambayan;
 * mostly English for John Tugare.
 */
class StudioTrivia
{
    public const DIR = 'data/studio-trivia';

    /** Every file, read and checked: [brandKey => set]. A broken file or card is left out. */
    public static function sets(): array
    {
        $out = [];
        foreach (glob(database_path(self::DIR . '/*.json')) ?: [] as $file) {
            $set = json_decode((string) file_get_contents($file), true);
            if (! is_array($set) || empty($set['brandKey']) || empty($set['items']) || ! is_array($set['items'])) {
                continue;
            }
            $topics = [];
            foreach ((array) ($set['topics'] ?? []) as $t) {
                if (! is_array($t) || empty($t['key']) || empty($t['label'])) {
                    continue;
                }
                $topics[(string) $t['key']] = array_filter([
                    'key' => (string) $t['key'],
                    'label' => (string) $t['label'],
                    'themeKey' => isset($t['themeKey']) ? (string) $t['themeKey'] : null,
                ], fn ($v) => $v !== null);
            }
            $items = [];
            foreach ($set['items'] as $it) {
                if (! is_array($it) || trim((string) ($it['body'] ?? '')) === '' || ! isset($topics[(string) ($it['topic'] ?? '')])) {
                    continue;
                }
                $items[] = array_filter([
                    'key' => (string) ($it['key'] ?? ''),
                    'topic' => (string) $it['topic'],
                    'body' => trim((string) $it['body']),
                    'answer' => trim((string) ($it['answer'] ?? '')),
                    'label' => trim((string) ($it['label'] ?? '')),
                    'source' => trim((string) ($it['source'] ?? '')),
                ], fn ($v) => $v !== '');
            }
            if (! $items) {
                continue;
            }
            $out[(string) $set['brandKey']] = [
                'key' => (string) $set['brandKey'],
                'themeKey' => (string) ($set['themeKey'] ?? ''),
                'topics' => array_values($topics),
                'items' => $items,
            ];
        }

        return $out;
    }

    /** For the editor: the sets of the active companies, in their order, named as in Settings. */
    public static function forEditor(Collection $brands): array
    {
        $sets = self::sets();
        $list = [];
        foreach ($brands as $brand) {
            if (isset($sets[$brand->brandKey])) {
                $list[] = array_merge($sets[$brand->brandKey], ['name' => $brand->name]);
            }
        }

        return $list;
    }
}
