<?php

namespace App\Services\Studio;

use App\Models\MeetClip;
use App\Models\MeetRecording;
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
 *    a Post library post's photo or reel, a Meet recording or clip). A file
 *    with no needed use is "not used".
 *  - blocks: deleting it would break something now, so it is refused: a
 *    post on its way (scheduled / publishing) or a Meet recording, whose
 *    episode page plays it (delete the recording in Meet instead).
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
        foreach (StudioProject::active()->forUser($uid)->select(['id', 'kind', 'name', 'timeline', 'lastExportId'])->cursor() as $p) {
            $what = ($p->kind === 'design' ? 'the design' : 'the project') . ' "' . $p->name . '"';
            foreach (self::idsIn((string) $p->timeline) as $id) {
                $add($id, 'project', 'In ' . $what, $p->openUrl(), true);
            }
            if ($p->lastExportId) {
                $add((int) $p->lastExportId, 'export', 'The latest export of ' . $what, $p->openUrl(), false);
            }
        }

        // posts: on their way (cannot be deleted), drafts, ones that can be retried, ones that went out
        $posts = StudioPost::active()->forUser($uid)->whereNotNull('mediaId')->where('status', '!=', 'canceled')
            ->select(['id', 'mediaId', 'status', 'scheduledAt', 'publishedAt'])->orderByDesc('id')->get();
        foreach ($posts as $post) {
            $url = route('studio-scheduler.index', ['post' => $post->id]);
            $at = $post->scheduledAt ? $post->scheduledAt->format('M j, g:i A') : null;
            match ($post->status) {
                'scheduled', 'publishing' => $add($post->mediaId, 'scheduled', 'A post on its way' . ($at ? ' (' . $at . ')' : ''), $url, true, true),
                'draft' => $add($post->mediaId, 'draft', 'A draft post in the Scheduler', $url, true),
                'failed', 'partial' => $add($post->mediaId, 'retry', 'A post that did not fully go out (it can be retried)', $url, true),
                default => $add($post->mediaId, 'posted', 'Posted' . (($post->publishedAt ?: $post->scheduledAt) ? ' ' . ($post->publishedAt ?: $post->scheduledAt)->format('M j, Y') : ''), $url, false),
            };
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
                foreach (StudioLibraryFile::active()->forUser($uid)->whereNotNull('mediaId')->select(['id', 'postId', 'kind', 'platform', 'mediaId'])->get() as $f) {
                    $lp = $libPosts->get($f->postId);
                    if (! $lp) {
                        continue;
                    }
                    $url = route('studio-posts.item', ['id' => $lp->id]);
                    $f->kind === 'reel'
                        ? $add((int) $f->mediaId, 'library', 'The reel of the Post library post "' . $lp->title . '"', $url, true)
                        : $add((int) $f->mediaId, 'library-photo', 'The last ' . $f->platform . ' photo drawn for "' . $lp->title . '" (it is drawn again when scheduled)', $url, false);
                }
            }
        }

        // Meet: a recording's video and sound and its edited copy play on its page and episode page
        if (Schema::hasTable('meet_recordings')) {
            $hasEdit = Schema::hasColumn('meet_recordings', 'editedMediaId');
            $cols = array_merge(['id', 'title', 'mediaId', 'audioMediaId'], $hasEdit ? ['editedMediaId'] : []);
            foreach (MeetRecording::active()->forUser($uid)->select($cols)->get() as $rec) {
                $url = route('meet-recording.show', ['id' => $rec->id]);
                $title = $rec->title ?: 'a meeting';
                foreach (['mediaId' => 'The recording of', 'audioMediaId' => 'The sound of the recording of', 'editedMediaId' => 'The edited copy of the recording of'] as $col => $label) {
                    if ($col === 'editedMediaId' && ! $hasEdit) {
                        continue;
                    }
                    if ($rec->{$col}) {
                        $add((int) $rec->{$col}, 'meet', $label . ' "' . $title . '" (delete it in Meet)', $url, true, true);
                    }
                }
            }
            if (Schema::hasTable('meet_clips')) {
                foreach (MeetClip::active()->forUser($uid)->whereNotNull('mediaId')->select(['id', 'recordingId', 'title', 'mediaId'])->get() as $clip) {
                    $add((int) $clip->mediaId, 'meet-clip', 'A reel clip of a meeting' . ($clip->title ? ' ("' . $clip->title . '")' : ''), route('meet-recording.show', ['id' => $clip->recordingId]), true);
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
