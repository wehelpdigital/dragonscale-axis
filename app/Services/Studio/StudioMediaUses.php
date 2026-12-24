<?php

namespace App\Services\Studio;

use App\Models\StudioLibraryFile;
use App\Models\StudioLibraryPost;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioProject;
use Illuminate\Support\Facades\Schema;

/**
 * Where each of an admin's Studio files is used (2026-12-10, the Media
 * library: "delete videos and photos that are not used anymore").
 *
 * A use is [type, label, url, needed, blocks]:
 *  - needed: something still draws or posts from the file (a project or
 *    design, a draft or scheduled post, a failed post that can be retried,
 *    a Post library post's photo or reel). A file with no needed use is
 *    "not used".
 *  - blocks: deleting it would break something now, so it is refused: a
 *    post on its way (scheduled / publishing).
 * (Meet was removed on 2026-12-14: its recordings stay in the library as
 * ordinary files, source "meet", and nothing holds them any more.)
 * Not needed, only told: the post already went out, the latest export of a
 * project (export it again any time), the last photo drawn for a library post.
 */
class StudioMediaUses
{
    /** @return array<int, list<array{type: string, label: string, url: ?string, needed: bool, blocks: bool}>> */
    public static function forUser(int $uid): array
    {
        $uses = [];
        $add = function (int $id, string $type, string $label, ?string $url, bool $needed, bool $blocks = false) use (&$uses) {
            if ($id > 0) {
                $uses[$id][] = compact('type', 'label', 'url', 'needed', 'blocks');
            }
        };

        // projects and designs: every "mediaId" in their timeline / design document
        $severalPages = [];
        foreach (StudioProject::active()->forUser($uid)->select(['id', 'usersId', 'kind', 'name', 'timeline', 'lastExportId'])->cursor() as $p) {
            $what = ($p->kind === 'design' ? 'the design' : 'the project') . ' "' . $p->name . '"';
            foreach (self::idsIn((string) $p->timeline) as $id) {
                $add($id, 'project', 'In ' . $what, $p->openUrl(), true);
            }
            if ($p->lastExportId) {
                $add((int) $p->lastExportId, 'export', 'The latest export of ' . $what, $p->openUrl(), false);
                if ($p->kind === 'design') {
                    $severalPages[(int) $p->lastExportId] = [$p, $what];
                }
            }
        }
        // a design of several pages: its other pages are part of the same export (2026-12-24)
        if ($severalPages) {
            $multi = StudioMedia::whereIn('id', array_keys($severalPages))->get(['id', 'meta'])->filter(fn ($m) => (int) (((array) $m->meta)['pages'] ?? 0) > 1);
            foreach ($multi as $m) {
                [$p, $what] = $severalPages[(int) $m->id];
                foreach ($p->lastExportIds() as $id) {
                    if ($id !== (int) $m->id) {
                        $add($id, 'export', 'The latest export of ' . $what, $p->openUrl(), false);
                    }
                }
            }
        }

        // posts: on their way (cannot be deleted), drafts, ones that can be retried, ones that went out
        // (2026-12-14: every file of a post with several photos, and each platform's own finished files)
        $posts = StudioPost::active()->forUser($uid)->where('status', '!=', 'canceled')->with('targets:id,postId,mediaIds,delete_status')
            ->select(['id', 'mediaId', 'mediaIds', 'status', 'scheduledAt', 'publishedAt'])->orderByDesc('id')->get();
        foreach ($posts as $post) {
            $url = route('studio-scheduler.index', ['post' => $post->id]);
            $at = $post->scheduledAt ? $post->scheduledAt->format('M j, g:i A') : null;
            $ids = $post->mediaIdList();
            foreach ($post->targets as $t) {
                $ids = array_merge($ids, array_map('intval', (array) $t->mediaIds));
            }
            foreach (array_unique(array_filter($ids)) as $id) {
                match ($post->status) {
                    'scheduled', 'publishing' => $add($id, 'scheduled', 'A post on its way' . ($at ? ' (' . $at . ')' : ''), $url, true, true),
                    'draft' => $add($id, 'draft', 'A draft post in the Scheduler', $url, true),
                    'failed', 'partial' => $add($id, 'retry', 'A post that did not fully go out (it can be retried)', $url, true),
                    default => $add($id, 'posted', 'Posted' . (($post->publishedAt ?: $post->scheduledAt) ? ' ' . ($post->publishedAt ?: $post->scheduledAt)->format('M j, Y') : ''), $url, false),
                };
            }
        }

        // the Post library: a post's photo, its reels, the last photo drawn for a platform
        if (Schema::hasTable('studio_library_posts')) {
            $libPosts = StudioLibraryPost::active()->forUser($uid)->select(['id', 'title', 'photoMediaId'])->get()->keyBy('id');
            foreach ($libPosts as $lp) {
                if ($lp->photoMediaId) {
                    $add((int) $lp->photoMediaId, 'library', 'The photo of the Post library post "' . $lp->title . '"', route('studio-posts.item', ['id' => $lp->id]), true);
                }
            }
            if (Schema::hasTable('studio_library_files')) {
                $extras = Schema::hasColumn('studio_library_files', 'mediaIds');
                foreach (StudioLibraryFile::active()->forUser($uid)->where(fn ($q) => $q->whereNotNull('mediaId')->when($extras, fn ($q) => $q->orWhereNotNull('mediaIds')))
                    ->select(array_merge(['id', 'postId', 'kind', 'platform', 'mediaId'], $extras ? ['mediaIds'] : []))->get() as $f) {
                    $lp = $libPosts->get($f->postId);
                    if (! $lp) {
                        continue;
                    }
                    $url = route('studio-posts.item', ['id' => $lp->id]);
                    // 2026-12-14: the photos added after a file's picture (a carousel) are the post's own
                    foreach (array_map('intval', (array) ($f->mediaIds ?? [])) as $extra) {
                        $add($extra, 'library', 'A photo of the Post library post "' . $lp->title . '" (' . $f->platform . ')', $url, true);
                    }
                    if (! $f->mediaId) {
                        continue;
                    }
                    $f->kind === 'reel'
                        ? $add((int) $f->mediaId, 'library', 'The reel of the Post library post "' . $lp->title . '"', $url, true)
                        : $add((int) $f->mediaId, 'library-photo', 'The last ' . $f->platform . ' photo drawn for "' . $lp->title . '" (it is drawn again when scheduled)', $url, false);
                }
            }
        }

        return $uses;
    }

    /** The uses of one file (the single delete asks before it goes). */
    public static function of(StudioMedia $m): array
    {
        return self::forUser((int) $m->usersId)[$m->id] ?? [];
    }

    /** The first use that stops a file from being deleted, or null. */
    public static function blocking(array $uses): ?array
    {
        foreach ($uses as $u) {
            if ($u['blocks']) {
                return $u;
            }
        }

        return null;
    }

    public static function needed(array $uses): bool
    {
        foreach ($uses as $u) {
            if ($u['needed']) {
                return true;
            }
        }

        return false;
    }

    /** Every file id a project's timeline or a design's document points at ("mediaId": 12 or "12"). */
    public static function idsIn(string $json): array
    {
        if ($json === '' || ! str_contains($json, 'ediaId')) {
            return [];
        }
        preg_match_all('/"(?:mediaId|reelMediaId)"\s*:\s*"?(\d+)/', $json, $m);

        return array_values(array_unique(array_map('intval', $m[1])));
    }
}
