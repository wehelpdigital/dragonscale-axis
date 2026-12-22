<?php

namespace App\Modules\SeoManager\Services\Desktop\Content;

use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoSite;

/**
 * The pages of a website whose TEXT is kept in a database DS AXIS writes to (2026-12-22; the user's
 * first run on anee.io: 20 of 23 things "not possible", because the texts are in the database and the
 * desktop app could only change code). The desktop app gets every live page as a JSON file, the local
 * Claude edits the files (it may look things up online), and each changed file is saved here: checked,
 * written, read back, and kept with what it was before, for Undo (SeoPageChange).
 *
 * A page has a version (a hash of its text): saving over a page that changed meanwhile is refused.
 */
abstract class ContentStore
{
    /** The store of a website, or null: its texts are in its code, or DS AXIS cannot reach them. */
    public static function for(?SeoSite $site): ?self
    {
        return $site && $site->businessKey === 'anee' && AneePages::owns($site) ? new AneePages() : null;
    }

    public static function byKey(string $key): ?self
    {
        return match ($key) {
            'anee' => new AneePages(),
            'tgblog' => new TgBlogPosts(),   // the content growth's TouristGuide.ph posts (not the desktop app's)
            default => null,
        };
    }

    abstract public function key(): string;

    /** Folder in the website's repository with the writing rules and the page checker, for the app to copy. */
    abstract public function repoFolder(): ?string;

    /** The id of the live page at an address, or null. */
    abstract public function find(string $url): ?int;

    /** The file name of a live page, as pages() gives it. */
    abstract public function file(int $id): ?string;

    /**
     * Live pages after an id, and the ids that are not live any more.
     *
     * @return array{pages: array<int, array{id: int, file: string, url: string, v: string, json: string}>, gone: int[], next: ?int}
     */
    abstract public function pages(int $after, ?string $since, int $n): array;

    /**
     * Checks a page and, unless $dry, writes it.
     *
     * @param ?int $id null = a new page
     * @param ?string $v the version the change was made on
     * @return array{id: int, url: string, title: string, isNew: bool, before: ?string, after: string, v: string}
     *
     * @throws ContentError
     */
    abstract public function save(string $file, string $json, ?int $id, ?string $v, string $who, bool $dry = false): array;

    /** Puts back what a change replaced (a page it made is taken down). Refuses when the page changed again since. */
    abstract public function undo(SeoPageChange $change, string $who): void;

    /** What changed, in lines a person can read: [{what, before, after}]. */
    abstract public function diff(SeoPageChange $change): array;
}
