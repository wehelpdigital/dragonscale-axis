<?php

namespace App\Modules\SeoManager\Services\Fixers;

use App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * anee.io's public pages (guides, crop problems, blog, features, answered questions) live in
 * the shared as_site_pages table that anee.io draws them from (AniSystem > Website pages).
 * The address is /{section}/{slug} (/question/{slug} for the "questions" section); the SEO
 * fields are metaTitle and metaDescription. A change is marked edited (editedAt / editedBy),
 * as the Website pages editor does, so anee.io's next shipment of its files leaves it alone.
 */
class AneeFixer extends Fixer
{
    const COLUMNS = ['title' => 'metaTitle', 'description' => 'metaDescription'];

    public function locate(string $url, string $field): ?array
    {
        if (!isset(self::COLUMNS[$field])) {
            return null;
        }
        if (!preg_match('#^([a-z0-9-]+)/([a-z0-9]+(?:-[a-z0-9]+)*)$#', self::path($url), $m)) {
            return null;
        }
        $section = $m[1] === 'question' ? 'questions' : $m[1];
        if (class_exists(AnisystemSitePagesController::class) && !isset(AnisystemSitePagesController::SECTIONS[$section])) {
            return null;
        }
        try {
            if (!Schema::hasTable('as_site_pages')) {
                return null;
            }
            $row = DB::table('as_site_pages')->where('deleteStatus', 1)->where('section', $section)->where('slug', $m[2])->first(['id']);
        } catch (\Throwable $e) {
            return null;
        }

        return $row ? [
            'fixer' => 'anee.as_site_pages', 'table' => 'as_site_pages', 'id' => (int) $row->id,
            'column' => self::COLUMNS[$field], 'label' => 'Website page #' . $row->id, 'url' => $url,
        ] : null;
    }

    public function read(array $target): ?string
    {
        $row = DB::table('as_site_pages')->where('id', (int) $target['id'])->first([$target['column']]);

        return $row ? (string) ($row->{$target['column']} ?? '') : null;
    }

    public function write(array $target, ?string $value, string $who): void
    {
        $max = $this->maxLength($target['column'] === 'metaTitle' ? 'title' : 'description');
        $value = $value === null || trim($value) === '' ? null : mb_substr(trim($value), 0, $max);
        $set = [$target['column'] => $value, 'updated_at' => now()];
        foreach (['editedAt' => now(), 'editedBy' => mb_substr($who, 0, 80)] as $col => $v) {
            if (Schema::hasColumn('as_site_pages', $col)) {
                $set[$col] = $v;
            }
        }
        DB::table('as_site_pages')->where('id', (int) $target['id'])->update($set);
    }

    public function maxLength(string $field): int
    {
        return $field === 'title' ? 120 : 320;
    }
}
