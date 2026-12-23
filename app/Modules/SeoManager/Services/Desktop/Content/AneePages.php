<?php

namespace App\Modules\SeoManager\Services\Desktop\Content;

use App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController as Editor;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoSite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * anee.io's guides, blog, varieties, pests, features... : the shared as_site_pages table the live site
 * draws (AniSystem > Website pages edits the same rows). A page is {section, slug, title, metaTitle,
 * metaDescription, focusKeyword, keywords, excerpt, heroImage, blocks}, the same shape as the files in
 * anee.io's repository (database/site-pages/{section}/{slug}.json), whose STYLE.md has the writing
 * rules and check.py the checks. A saved page is marked edited (editedAt / editedBy), so anee.io's next
 * shipment of its files leaves it alone.
 */
final class AneePages extends ContentStore
{
    const LIVE = 'https://anee.io';
    const FIELDS = ['section', 'slug', 'lang', 'category', 'title', 'metaTitle', 'metaDescription', 'focusKeyword', 'keywords', 'excerpt', 'heroImage', 'blocks'];
    const JSON = ['keywords', 'heroImage', 'blocks'];
    const MAX = ['title' => 200, 'metaTitle' => 120, 'metaDescription' => 320, 'focusKeyword' => 120, 'category' => 60];
    const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** Picture addresses DS AXIS has just seen load (PictureMend): accepted though no other page shows them. */
    public array $verified = [];

    /** The site whose pages these are (the company can have others: the shop). */
    public static function owns(SeoSite $site): bool
    {
        $bare = fn (?string $h) => preg_replace('/^www\./', '', strtolower((string) $h));

        return in_array($bare($site->host), array_filter(['anee.io', $bare(parse_url((string) config('anisystem.url'), PHP_URL_HOST))]), true);
    }

    public function key(): string
    {
        return 'anee';
    }

    public function repoFolder(): ?string
    {
        return 'database/site-pages';
    }

    // ------------------------------------------------------------------ reading

    private function live()
    {
        $q = DB::table('as_site_pages')->where('deleteStatus', 1)->where('status', 'published');
        if (Schema::hasColumn('as_site_pages', 'showIn')) {
            $q->where(fn ($w) => $w->whereNull('showIn')->orWhere('showIn', '!=', 'tech'));   // the members' blog has no public address
        }

        return $q;
    }

    public function find(string $url): ?int
    {
        if (!preg_match('#^/?([a-z0-9-]+)/([a-z0-9]+(?:-[a-z0-9]+)*)/?$#', (string) parse_url($url, PHP_URL_PATH), $m)) {
            return null;
        }
        $id = $this->live()->where('section', $m[1] === 'question' ? 'questions' : $m[1])->where('slug', $m[2])->value('id');

        return $id ? (int) $id : null;
    }

    public function file(int $id): ?string
    {
        $r = $this->live()->where('id', $id)->first(['section', 'slug']);

        return $r ? $r->section . '/' . $r->slug . '.json' : null;
    }

    /** One live page as pages() gives it, with the page itself: [id, file, url, v, page], or null. */
    public function one(int $id): ?array
    {
        $r = $this->live()->where('id', $id)->first(array_merge(['id'], self::FIELDS));
        if (!$r) {
            return null;
        }
        $p = self::shape($r);

        return ['id' => (int) $r->id, 'file' => self::name($p), 'url' => Editor::liveUrl($p['section'], $p['slug']), 'v' => self::version($p), 'page' => $p];
    }

    /** A row as its file. */
    private static function shape(object $r): array
    {
        $p = [];
        foreach (self::FIELDS as $f) {
            $p[$f] = in_array($f, self::JSON, true) ? json_decode((string) ($r->$f ?? ''), true) : ($r->$f ?? null);
        }
        $p['lang'] = $p['lang'] ?: 'en';
        $p['keywords'] = array_values((array) ($p['keywords'] ?: []));
        $p['blocks'] = array_values((array) ($p['blocks'] ?: []));

        return $p;
    }

    /** The same for the same text, whatever order the database gives a JSON column's keys back in. */
    private static function version(array $page): string
    {
        $sort = function ($x) use (&$sort) {
            if (!is_array($x)) {
                return $x;
            }
            if (!array_is_list($x)) {
                ksort($x);
            }

            return array_map($sort, $x);
        };

        return sha1((string) json_encode($sort($page), self::FLAGS));
    }

    private static function name(array $p): string
    {
        return $p['section'] . '/' . $p['slug'] . '.json';
    }

    public function pages(int $after, ?string $since, int $n): array
    {
        $rows = $this->live()->where('id', '>', $after)->when($since, fn ($q) => $q->where('updated_at', '>=', $since))->orderBy('id')->limit($n)->get(array_merge(['id'], self::FIELDS));
        $out = $rows->map(function ($r) {
            $p = self::shape($r);

            return ['id' => (int) $r->id, 'file' => self::name($p), 'url' => Editor::liveUrl($p['section'], $p['slug']), 'v' => self::version($p), 'json' => json_encode($p, self::FLAGS | JSON_PRETTY_PRINT)];
        })->all();
        // the first call of an update also says what is not live any more
        $gone = [];
        if ($since && $after === 0) {
            $changed = DB::table('as_site_pages')->where('updated_at', '>=', $since)->limit(5000)->pluck('id');
            $gone = $changed->diff($this->live()->whereIn('id', $changed)->pluck('id'))->map(fn ($x) => (int) $x)->values()->all();
        }

        return ['pages' => $out, 'gone' => $gone, 'next' => count($out) === $n ? (int) $rows->last()->id : null];
    }

    // ------------------------------------------------------------------ fitting a new page DS AXIS wrote (2026-12-24)

    /**
     * A new page DS AXIS wrote (content growth), made to fit what anee.io keeps before it is saved, so it is
     * not refused for what DS AXIS can put right itself (the live database, 2026-12-24: every waiting article
     * was refused): each block only with the fields its kind has (Editor::clean, a heading keeps its id), no
     * picture anee.io does not have (the main one too), a link that leads nowhere left as its words, an address
     * that is taken another, an empty Google title / description / first paragraph filled from the others, and
     * no text longer than fits. [the page, what was changed]
     */
    public function fit(array $p): array
    {
        $did = [];
        $str = fn ($v) => is_scalar($v) ? trim((string) $v) : '';
        $blocks = [];
        foreach (is_array($p['blocks'] ?? null) ? array_values($p['blocks']) : [] as $b) {
            $type = is_array($b) && is_string($b['type'] ?? null) ? $b['type'] : '';
            $k = isset(Editor::BLOCKS[$type]) ? (Editor::clean([$b])[0] ?? null) : null;
            if (!$k) {
                $did['blocks'] = 'blocks kept to what anee.io takes';
                continue;
            }
            if ($type === 'heading' && preg_match('/^[a-z0-9-]{1,80}$/', (string) ($b['id'] ?? ''))) {
                $k['id'] = $b['id'];
            }
            if ($k != $b) {
                $did['blocks'] = 'blocks kept to what anee.io takes';
            }
            if ($type === 'image' && !$this->pictureOk((string) $k['src'])) {
                $did['pictures'] = 'pictures anee.io does not have left out';
                continue;
            }
            $blocks[] = $k;
        }
        $hero = is_array($p['heroImage'] ?? null) ? $p['heroImage'] : null;
        if ($hero && !$this->pictureOk($str($hero['src'] ?? ''))) {
            $hero = null;
            $did['pictures'] = 'pictures anee.io does not have left out';
        }
        $p['heroImage'] = $hero;
        // links to pages that are not there: their words stay
        $section = $str($p['section'] ?? '');
        $slug = $str($p['slug'] ?? '');
        $own = '/' . $section . '/' . $slug;
        $dead = [];
        foreach (self::linked(['excerpt' => (string) ($p['excerpt'] ?? ''), 'blocks' => $blocks]) as $u) {
            [, $sec] = explode('/', $u);
            if (isset(Editor::SECTIONS[$sec === 'question' ? 'questions' : $sec]) && $u !== $own && !$this->find($u) && !$this->opens($u)) {
                $dead[] = $u;
            }
        }
        if ($dead) {
            $unlink = function ($v) use ($dead) {
                return is_string($v) ? preg_replace_callback('#\[([^\]]+)\]\(([^)\s]+)\)#', function ($m) use ($dead) {
                    $path = preg_replace('#/?(?:[\#?].*)?$#', '', $m[2]);

                    return in_array($path, $dead, true) ? $m[1] : $m[0];
                }, $v) : $v;
            };
            $p['excerpt'] = $unlink((string) ($p['excerpt'] ?? ''));
            array_walk_recursive($blocks, function (&$v, $k) use ($unlink) {
                $v = in_array($k, ['type', 'url', 'src', 'tone', 'style', 'id'], true) ? $v : $unlink($v);
            });
            $blocks = array_values(array_filter(array_map(function ($b) use ($dead) {
                if (in_array($b['type'], ['links', 'sources'], true)) {
                    $b['items'] = array_values(array_filter($b['items'], fn ($x) => !in_array(rtrim((string) preg_replace('#[\#?].*$#', '', $x['url']), '/'), $dead, true)));

                    return $b['items'] ? $b : null;
                }

                return $b['type'] === 'cta' && in_array(rtrim((string) preg_replace('#[\#?].*$#', '', $b['url']), '/'), $dead, true) ? array_merge($b, ['url' => '/signup']) : $b;
            }, $blocks)));
            $did['links'] = 'links to pages that are not there left as words';
        }
        $p['blocks'] = $blocks;
        // a free address
        if ($section !== '' && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) && DB::table('as_site_pages')->where('section', $section)->where('slug', $slug)->exists()) {
            $base = mb_substr($slug, 0, 110);
            for ($i = 2; $i < 60 && DB::table('as_site_pages')->where('section', $section)->where('slug', $base . '-' . $i)->exists(); $i++) {
            }
            $p['slug'] = $base . '-' . $i;
            $did['slug'] = 'a free address (/' . $section . '/' . $p['slug'] . ')';
        }
        // the words Google shows, never empty or too long
        $plain = fn (string $t) => trim((string) preg_replace('/\s+/u', ' ', preg_replace('/\[([^\]]+)\]\([^)]*\)|[*_#>`]/u', '$1', $t)));
        $first = '';
        foreach ($blocks as $b) {
            if ($b['type'] === 'text' && $b['text'] !== '') {
                $first = $plain($b['text']);
                break;
            }
        }
        $fill = ['title' => [$str($p['title'] ?? ''), $str($p['metaTitle'] ?? '')], 'metaTitle' => [$str($p['metaTitle'] ?? ''), $str($p['title'] ?? '')],
            'excerpt' => [$str($p['excerpt'] ?? ''), $str($p['metaDescription'] ?? ''), $first], 'metaDescription' => [$str($p['metaDescription'] ?? ''), $plain($str($p['excerpt'] ?? '')), $first]];
        foreach ($fill as $f => $from) {
            $v = (string) (array_values(array_filter($from, 'strlen'))[0] ?? '');
            if ($v !== $str($p[$f] ?? '')) {
                $did['words'] = 'an empty title, Google title, description or first paragraph filled in';
            }
            $p[$f] = $v;
        }
        foreach (self::MAX as $f => $max) {
            if (mb_strlen($str($p[$f] ?? '')) > $max) {
                $p[$f] = self::cutWords($str($p[$f]), $max);
                $did['long'] = 'texts cut to what fits';
            }
        }

        return [$p, array_values($did)];
    }

    /** At most $max characters, at the end of a word. */
    public static function cutWords(string $t, int $max): string
    {
        if (mb_strlen($t) <= $max) {
            return $t;
        }
        $cut = mb_substr($t, 0, $max);
        $sp = mb_strrpos($cut, ' ');

        return rtrim($sp !== false && $sp > $max * 0.6 ? mb_substr($cut, 0, $sp) : $cut, " ,;:-");
    }

    /**
     * The live page that has this search as its own already (its focusKeyword), other than this one: a second
     * page would compete with it on Google. [section, slug] or null.
     */
    public function owner(string $focusKeyword, string $section, string $slug): ?array
    {
        $k = mb_strtolower(trim($focusKeyword));
        if ($k === '') {
            return null;
        }
        $twin = $this->live()->whereRaw('LOWER(focusKeyword) = ?', [$k])->where(fn ($q) => $q->where('section', '!=', $section)->orWhere('slug', '!=', $slug))->first(['section', 'slug']);

        return $twin ? [(string) $twin->section, (string) $twin->slug] : null;
    }

    // ------------------------------------------------------------------ saving

    public function save(string $file, string $json, ?int $id, ?string $v, string $who, bool $dry = false): array
    {
        $in = json_decode($json, true);
        if (!is_array($in)) {
            throw new ContentError([$file . ' is not valid JSON: ' . json_last_error_msg() . '.']);
        }
        $row = $id ? DB::table('as_site_pages')->where('id', $id)->where('deleteStatus', 1)->lockForUpdate()->first() : null;
        if ($id && !$row) {
            throw new ContentError([$file . ': this page is not there any more.'], 'gone');
        }
        $old = $row ? self::shape($row) : null;
        if ($old && $v !== null && self::version($old) !== $v) {
            throw new ContentError([$file . ': somebody changed this page meanwhile.'], 'conflict');
        }
        $new = $this->clean($file, $in, $old);
        if ($old && self::version($new) === self::version($old)) {
            throw new ContentError([$file . ': nothing is different.'], 'same');
        }
        $out = [
            'id' => (int) $id, 'url' => Editor::liveUrl($new['section'], $new['slug']), 'title' => (string) $new['title'], 'isNew' => !$old,
            'before' => $old ? json_encode($old, self::FLAGS) : null, 'after' => json_encode($new, self::FLAGS), 'v' => self::version($new),
        ];
        if ($dry) {
            return $out;
        }
        $now = now();
        $set = $this->columns($new) + ['editedAt' => $now, 'editedBy' => mb_substr($who, 0, 80), 'updated_at' => $now];
        if ($old) {
            DB::table('as_site_pages')->where('id', $id)->update($set);
        } else {
            $out['id'] = $id = (int) DB::table('as_site_pages')->insertGetId($set + ['status' => 'published', 'publishedAt' => $now, 'sortOrder' => 999, 'deleteStatus' => 1, 'created_at' => $now]);
        }
        $back = DB::table('as_site_pages')->where('id', $id)->first();
        if (!$back || self::version(self::shape($back)) !== $out['v']) {
            throw new RuntimeException($file . ' did not read back as it was written. Nothing was changed.');   // the caller's transaction puts it back
        }

        return $out;
    }

    private function columns(array $p): array
    {
        $set = [];
        foreach (self::FIELDS as $f) {
            $set[$f] = in_array($f, self::JSON, true) ? json_encode($p[$f], self::FLAGS) : $p[$f];
        }

        return $set;
    }

    /** The page as it will be stored, or everything that is wrong with it. */
    private function clean(string $file, array $in, ?array $old): array
    {
        $bad = [];
        $text = fn (string $f) => is_scalar($in[$f] ?? null) ? trim((string) $in[$f]) : '';
        $p = ['section' => $text('section'), 'slug' => $text('slug'), 'lang' => $text('lang') ?: 'en'];
        // a section the Website pages editor does not know (anee.io's nutrients) keeps its pages, but gets no new ones from here
        if ((!isset(Editor::SECTIONS[$p['section']]) && ($old['section'] ?? null) !== $p['section']) || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $p['slug']) || mb_strlen($p['slug']) > 120) {
            throw new ContentError([$file . ': "section" must be one of the folders here, and "slug" small letters, numbers and single dashes.']);
        }
        if ($file !== self::name($p)) {
            $bad[] = 'The file is ' . $file . ' but its section and slug say ' . self::name($p) . '. A page keeps its address.';
        }
        if ($old && ($old['section'] !== $p['section'] || $old['slug'] !== $p['slug'] || $old['lang'] !== $p['lang'])) {
            $bad[] = 'The section, slug and lang of a page that exists may not change.';
        }
        if (!in_array($p['lang'], ['en', 'tl'], true)) {
            $bad[] = 'lang must be "en" or "tl".';
        }
        if (!$old && DB::table('as_site_pages')->where('section', $p['section'])->where('slug', $p['slug'])->exists()) {
            $bad[] = 'The address /' . $p['section'] . '/' . $p['slug'] . ' is taken (perhaps by a draft or a removed page). Use another slug.';
        }
        foreach (self::MAX as $f => $max) {
            $same = $old && $old[$f] !== null && trim((string) $old[$f]) === $text($f);
            $p[$f] = $same ? $old[$f] : ($text($f) ?: null);
            if (!$same && mb_strlen((string) $p[$f]) > $max) {
                $bad[] = $f . ' has ' . mb_strlen((string) $p[$f]) . ' characters, at most ' . $max . ' fit.';
            }
        }
        $p['excerpt'] = $old && trim((string) $old['excerpt']) === $text('excerpt') ? $old['excerpt'] : ($text('excerpt') ?: null);
        foreach (['title', 'metaTitle', 'metaDescription', 'excerpt'] as $f) {
            if ((string) $p[$f] === '' && (!$old || (string) $old[$f] !== '')) {
                $bad[] = $f . ' is empty.';
            }
        }
        $p['keywords'] = $old && ($in['keywords'] ?? null) == $old['keywords'] ? $old['keywords']
            : array_values(array_filter(array_map(fn ($k) => is_scalar($k) ? trim((string) $k) : '', (array) ($in['keywords'] ?? [])), 'strlen'));
        $p['heroImage'] = $this->hero($in['heroImage'] ?? null, $old);
        $blocks = is_array($in['blocks'] ?? null) ? array_values($in['blocks']) : [];
        if (!$blocks) {
            $bad[] = 'There are no blocks.';
        }
        $p['blocks'] = [];
        foreach ($blocks as $n => $b) {
            $same = $old && in_array($b, $old['blocks'], false);   // untouched: kept to the letter, with whatever it holds
            $k = $same ? $b : $this->block($b, $n + 1, $bad);
            if ($k) {
                $p['blocks'][] = $k;
            }
        }
        $before = $old ? count($old['blocks']) : 0;
        if ($before > 8 && count($p['blocks']) < $before / 2) {
            $bad[] = 'Half of the page is gone (' . $before . ' blocks before, ' . count($p['blocks']) . ' now). Keep what people read.';
        }
        $this->words($p, $old, $bad);
        $this->links($p, $old, $bad);
        $this->pictures($p, $old, $bad);
        if ($p['focusKeyword'] && (!$old || mb_strtolower((string) $old['focusKeyword']) !== mb_strtolower($p['focusKeyword']))) {
            $twin = $this->live()->whereRaw('LOWER(focusKeyword) = ?', [mb_strtolower($p['focusKeyword'])])
                ->where(fn ($q) => $q->where('section', '!=', $p['section'])->orWhere('slug', '!=', $p['slug']))->first(['section', 'slug']);
            if ($twin) {
                $bad[] = 'The focusKeyword "' . $p['focusKeyword'] . '" belongs to /' . $twin->section . '/' . $twin->slug . ' already.';
            }
        }
        if ($bad) {
            throw new ContentError(array_map(fn ($x) => $file . ': ' . $x, array_values(array_unique($bad))));
        }

        return array_replace(array_fill_keys(self::FIELDS, null), $p);
    }

    /** One changed or new block: only the fields its kind has, and nothing the editor would silently drop. */
    private function block($b, int $n, array &$bad): ?array
    {
        $type = is_array($b) && is_string($b['type'] ?? null) ? $b['type'] : '';
        if (!isset(Editor::BLOCKS[$type])) {
            $bad[] = 'Block ' . $n . ' has the unknown type "' . mb_substr($type, 0, 30) . '". Use: ' . implode(', ', array_keys(Editor::BLOCKS)) . '.';

            return null;
        }
        $k = Editor::clean([$b])[0] ?? null;
        if ($k && $type === 'heading' && preg_match('/^[a-z0-9-]{1,80}$/', (string) ($b['id'] ?? ''))) {
            $k['id'] = $b['id'];   // the place a link points at
        }
        $size = fn ($x) => mb_strlen(preg_replace('/\s+/u', '', implode('', self::strings($x))));
        if (!$k || $size($k) < $size($b)) {
            $bad[] = 'Block ' . $n . ' (' . $type . ') has fields this kind of block does not take, or a text that is too long. Write it like the others of its kind.';
        }

        return $k;
    }

    /** Every text in a block, without its type and settings. */
    private static function strings($x, string $key = ''): array
    {
        if (is_array($x)) {
            $out = [];
            foreach ($x as $k => $v) {
                $out = array_merge($out, self::strings($v, (string) $k));
            }

            return $out;
        }

        return is_string($x) && !in_array($key, ['type', 'tone', 'style', 'id'], true) ? [trim($x)] : [];
    }

    private function hero($h, ?array $old): ?array
    {
        if ($old && $h == $old['heroImage']) {
            return $old['heroImage'];
        }
        $h = is_array($h) ? $h : [];
        $src = trim((string) ($h['src'] ?? ''));

        return $src === '' ? null : ['src' => mb_substr($src, 0, 500), 'alt' => mb_substr(trim((string) ($h['alt'] ?? '')), 0, 250), 'credit' => mb_substr(trim((string) ($h['credit'] ?? '')), 0, 250)];
    }

    /** No HTML or scripts in the texts: anee.io draws them as text, links and bold. */
    private function words(array $p, ?array $old, array &$bad): void
    {
        $had = $old ? implode("\n", self::strings([$old['title'], $old['excerpt'], $old['blocks']])) : '';
        foreach (self::strings([$p['title'], $p['metaTitle'], $p['metaDescription'], $p['excerpt'], $p['blocks']]) as $t) {
            if (preg_match('#</?[a-z][a-z0-9]*(?:\s[^>]*)?/?>|javascript:|\bdata:text#i', $t, $m) && !str_contains($had, $m[0])) {
                $bad[] = 'No HTML in the texts: "' . mb_substr($m[0], 0, 60) . '". Links are [words](/address), bold is **words**.';

                return;
            }
        }
    }

    /** The addresses of this site's pages a page links to: in its texts and in its links, cta blocks. */
    private static function linked(array $p): array
    {
        $re = '#^(/[a-z0-9-]+/[a-z0-9-]+)/?(?:[\#?].*)?$#';
        preg_match_all('#\]\(([^)\s]+)\)#', $p['excerpt'] . "\n" . implode("\n", self::strings($p['blocks'])), $m);
        $urls = $m[1];
        array_walk_recursive($p['blocks'], function ($v, $k) use (&$urls) {
            if ($k === 'url' && is_string($v)) {
                $urls[] = $v;
            }
        });
        $out = [];
        foreach ($urls as $u) {
            if (preg_match($re, $u, $x)) {
                $out[$x[1]] = true;
            }
        }

        return array_keys($out);
    }

    /** Links to pages of this site that do not exist: only the ones that are new on the page. */
    private function links(array $p, ?array $old, array &$bad): void
    {
        $missing = [];
        foreach (array_diff(self::linked($p), $old ? self::linked($old) : []) as $u) {
            [, $section, $slug] = explode('/', $u);
            $known = isset(Editor::SECTIONS[$section === 'question' ? 'questions' : $section]);
            if ($known && $u !== '/' . $p['section'] . '/' . $p['slug'] && !$this->find($u) && !$this->opens($u)) {
                $missing[] = $u;   // (the varieties' hubs are drawn by anee.io's own code: no row here, but they open)
            }
        }
        if ($missing) {
            $bad[] = 'These links lead nowhere: ' . implode(', ', array_slice($missing, 0, 8)) . '. Link only to pages in this folder.';
        }
    }

    /** Only pictures anee.io has already: a new one has to be uploaded by a person. */
    private function pictures(array $p, ?array $old, array &$bad): void
    {
        $of = function (?array $x): array {
            $src = [(string) ($x['heroImage']['src'] ?? '')];
            foreach ($x['blocks'] ?? [] as $b) {
                $src[] = ($b['type'] ?? '') === 'image' ? (string) ($b['src'] ?? '') : '';
            }

            return array_values(array_unique(array_filter($src, 'strlen')));
        };
        foreach (array_diff($of($p), $of($old)) as $src) {
            if (!$this->pictureOk($src)) {
                $bad[] = 'The picture ' . mb_substr($src, 0, 120) . ' is not on the website. Use only pictures that other pages here show, or none.';
            }
        }
        foreach ($p['blocks'] as $b) {
            if (($b['type'] ?? '') === 'image' && trim((string) ($b['alt'] ?? '')) === '' && !($old && in_array($b, $old['blocks'], false))) {
                $bad[] = 'A picture has no alt text.';
            }
        }
    }

    /** A picture anee.io has: one DS AXIS just saw load, one of its own files that opens, or one another live page shows. */
    private function pictureOk(string $src): bool
    {
        if ($src === '') {
            return false;
        }
        if (in_array($src, $this->verified, true)) {
            return true;
        }
        $own = preg_match('#^/images/[A-Za-z0-9/_.-]+\.(?:webp|jpe?g|png|gif|svg)$#', $src) && !str_contains($src, '..');
        $like = '%' . addcslashes(str_replace('"', '', $src), '%_\\') . '%';

        return $own ? $this->opens($src)
            : $this->live()->where(fn ($q) => $q->where('blocks', 'like', $like)->orWhere('heroImage', 'like', $like))->exists();
    }

    /** Does this path open on the live website? anee.io's public address first: ANISYSTEM_URL can be empty or a developer's copy. */
    private function opens(string $path): bool
    {
        $set = rtrim(trim((string) config('anisystem.url')), '/');
        foreach (array_unique([self::LIVE, preg_match('#^https?://#i', $set) ? $set : self::LIVE]) as $base) {
            try {
                if (Http::timeout(12)->withHeaders(['User-Agent' => 'DS-AXIS-SEO/1.0 (link check)'])->head($base . $path)->successful()) {
                    return true;
                }
            } catch (\Throwable) {
                // (this address cannot be reached: the next one)
            }
        }

        return false;
    }

    // ------------------------------------------------------------------ undo, and what changed

    public function undo(SeoPageChange $change, string $who): void
    {
        $row = DB::table('as_site_pages')->where('id', $change->pageId)->lockForUpdate()->first();
        if (!$row || (int) $row->deleteStatus !== 1) {
            throw new RuntimeException('This page is not there any more.');
        }
        if (self::version(self::shape($row)) !== self::version((array) json_decode((string) $change->after, true))) {
            throw new RuntimeException('The page was changed again since; undoing would lose that change. Edit it in anee.io > Website pages.');
        }
        $by = ['editedAt' => now(), 'editedBy' => mb_substr($who, 0, 80), 'updated_at' => now()];
        if ($change->isNew) {
            DB::table('as_site_pages')->where('id', $row->id)->update(['status' => 'draft'] + $by);   // a draft, not deleted: nothing written is lost
        } else {
            DB::table('as_site_pages')->where('id', $row->id)->update($this->columns((array) json_decode((string) $change->before, true)) + $by);
        }
    }

    public function diff(SeoPageChange $change): array
    {
        $a = (array) json_decode((string) $change->before, true);
        $b = (array) json_decode((string) $change->after, true);
        $out = [];
        foreach (['title' => 'Heading', 'metaTitle' => 'Google title', 'metaDescription' => 'Google description', 'focusKeyword' => 'Main keyword', 'excerpt' => 'First paragraph'] as $f => $label) {
            if (($a[$f] ?? null) !== ($b[$f] ?? null)) {
                $out[] = ['what' => $label, 'before' => $a[$f] ?? null, 'after' => $b[$f] ?? null];
            }
        }
        if (($a['heroImage'] ?? null) != ($b['heroImage'] ?? null)) {
            $out[] = ['what' => 'Main picture', 'before' => $a['heroImage']['src'] ?? null, 'after' => $b['heroImage']['src'] ?? null];
        }
        $line = fn ($x) => mb_substr(preg_replace('/\s+/u', ' ', implode(' · ', array_filter(self::strings($x), 'strlen'))), 0, 1500);
        $was = array_map($line, $a['blocks'] ?? []);
        $is = array_map($line, $b['blocks'] ?? []);
        foreach (array_diff($is, $was) as $t) {
            $out[] = ['what' => 'Added', 'before' => null, 'after' => $t];
        }
        foreach (array_diff($was, $is) as $t) {
            $out[] = ['what' => 'Taken out', 'before' => $t, 'after' => null];
        }

        return $out;
    }
}
