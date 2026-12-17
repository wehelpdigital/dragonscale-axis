<?php

namespace App\Modules\SeoManager\Services\Fixers;

use App\Support\RgDb;

/**
 * TouristGuide.ph's pages live in the rg_* tables the live site reads (RgDb: the shared
 * database). Blog posts (/blog/{slug}) are rg_blog_posts, the fixed pages (/, /about...,
 * /{slug}) rg_static_pages, and the keyword landing pages (/{slug}) rg_seo_pages. Each has
 * meta_title and meta_description.
 */
class TouristGuideFixer extends Fixer
{
    /** The fixed pages whose address is not their slug (as in RgStaticPagesController::SPECIAL_SLUG_URLS). */
    const SPECIAL = [
        '' => 'home',
        'about-tourist-guide-ph' => 'about',
        'contact' => 'contact',
        'terms' => 'terms',
        'privacy' => 'privacy',
        'tourist-spots-destinations-philippines' => 'destinations',
        'food-trip' => 'food-trip',
        'blog' => 'blog-index',
        'register' => 'register-page',
        'login' => 'login-page',
    ];

    const COLUMNS = ['title' => 'meta_title', 'description' => 'meta_description'];

    public function locate(string $url, string $field): ?array
    {
        if (!isset(self::COLUMNS[$field])) {
            return null;
        }
        $column = self::COLUMNS[$field];
        $path = self::path($url);

        $try = [];
        if (preg_match('#^blog/([a-z0-9-]+)$#', $path, $m)) {
            $try[] = ['rg_blog_posts', $m[1], 'Blog post'];
        }
        if (array_key_exists($path, self::SPECIAL)) {
            $try[] = ['rg_static_pages', self::SPECIAL[$path], 'Site page'];
        }
        if (preg_match('#^[a-z0-9-]+$#', $path)) {
            $try[] = ['rg_seo_pages', $path, 'Keyword page'];
            $try[] = ['rg_static_pages', $path, 'Site page'];
        }

        foreach ($try as [$table, $slug, $label]) {
            try {
                if (!RgDb::schema()->hasTable($table) || !RgDb::schema()->hasColumn($table, $column)) {
                    continue;
                }
                $row = RgDb::table($table)->where('slug', $slug)->first(['id']);
            } catch (\Throwable $e) {
                continue;
            }
            if ($row) {
                return ['fixer' => 'touristguideph.' . $table, 'table' => $table, 'id' => (int) $row->id, 'column' => $column, 'label' => $label . ' #' . $row->id, 'url' => $url];
            }
        }

        return null;
    }

    public function read(array $target): ?string
    {
        $row = RgDb::table($target['table'])->where('id', (int) $target['id'])->first([$target['column']]);

        return $row ? (string) ($row->{$target['column']} ?? '') : null;
    }

    public function write(array $target, ?string $value, string $who): void
    {
        // the columns are nullable: an empty value (an undo of a page that had none) goes back to null
        $value = $value === null || trim($value) === '' ? null : mb_substr(trim($value), 0, $this->maxLength($target['column'] === 'meta_title' ? 'title' : 'description'));
        $set = [$target['column'] => $value];
        if (RgDb::schema()->hasColumn($target['table'], 'updated_at')) {
            $set['updated_at'] = now();
        }
        RgDb::table($target['table'])->where('id', (int) $target['id'])->update($set);
    }

    public function maxLength(string $field): int
    {
        return $field === 'title' ? 255 : 500;
    }
}
