<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioMedia;
use App\Services\Studio\StudioMediaTrash;
use App\Services\Studio\StudioMediaUses;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Studio > Media library (2026-12-10, the user: "add a media library feature
 * so that i can delete videos and photos that are not used anymore").
 *
 * Every file of the admin (videos, photos, music and sounds) with where it is
 * used (StudioMediaUses), the space it takes, and a "Not used" view to clear
 * out what nothing needs: one file or many at once. A deleted file waits in
 * "Recently deleted" for 30 days (put back, or delete forever), then
 * studio:media-purge removes its bytes (StudioMediaTrash). Files a post on its
 * way or a Meet recording uses cannot be deleted.
 */
class StudioMediaLibraryController extends StudioBaseController
{
    private const PER_PAGE = 60;

    /** Files read for one view. */
    private const CAP = 3000;

    public const VIEWS = ['all' => 'All files', 'unused' => 'Not used', 'used' => 'In use', 'trash' => 'Recently deleted'];

    public const SORTS = ['new' => 'Newest first', 'old' => 'Oldest first', 'big' => 'Biggest first'];

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }

        return view('studio.media-library', [
            'filters' => $this->filters($request),
            'views' => self::VIEWS,
            'sorts' => self::SORTS,
            'sources' => StudioMedia::SOURCES,
            'days' => StudioMediaTrash::DAYS,
            'routes' => [
                'data' => route('studio-media-library.data'),
                'action' => route('studio-media-library.action'),
                'scheduler' => route('studio-scheduler.index'),
                'exports' => route('studio-exports.index'),
                'studio' => route('studio.index'),
            ],
        ]);
    }

    /** ?view=all|unused|used|trash&kind=video|image|audio&source=&sort=new|old|big&q=&page= */
    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The Studio is not installed on this server yet.');
        }
        $uid = $this->uid();
        $f = $this->filters($request);
        $page = max(1, (int) $request->query('page', 1));
        $uses = StudioMediaUses::forUser($uid);

        $live = $this->rows(StudioMedia::active()->forUser($uid)->where('status', 'ready'), $f['sort'])
            ->map(fn (StudioMedia $m) => $this->row($m, $uses[$m->id] ?? []));
        $trash = $this->rows(StudioMedia::forUser($uid)->where('delete_status', 'deleted')->where('status', 'ready'), $f['sort'])
            ->reject(fn (StudioMedia $m) => StudioMediaTrash::isPurged($m))
            ->map(fn (StudioMedia $m) => $this->row($m, $uses[$m->id] ?? [], true));

        $stats = [
            'files' => $live->count(),
            'bytes' => $live->sum('size'),
            'unused' => $live->where('needed', false)->count(),
            'unusedBytes' => $live->where('needed', false)->sum('size'),
            'trash' => $trash->count(),
            'trashBytes' => $trash->sum('size'),
        ];

        $pool = $f['view'] === 'trash' ? $trash : $live;
        $pool = $pool->filter(fn ($r) => $this->fits($r, $f))->values();
        $counts = [
            'all' => $live->filter(fn ($r) => $this->fits($r, $f))->count(),
            'unused' => $live->filter(fn ($r) => ! $r['needed'] && $this->fits($r, $f))->count(),
            'used' => $live->filter(fn ($r) => $r['needed'] && $this->fits($r, $f))->count(),
            'trash' => $trash->filter(fn ($r) => $this->fits($r, $f))->count(),
        ];
        if ($f['view'] === 'unused') {
            $pool = $pool->where('needed', false)->values();
        } elseif ($f['view'] === 'used') {
            $pool = $pool->where('needed', true)->values();
        }

        return $this->ok([
            'items' => $pool->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values(),
            'total' => $pool->count(),
            'page' => $page,
            'hasMore' => $pool->count() > $page * self::PER_PAGE,
            'counts' => $counts,
            'stats' => $stats,
            // "Select all" picks every file of this view and these filters, also the ones not shown yet
            'all' => $pool->reject(fn ($r) => $r['blocked'] && ! $r['deleted'])->map(fn ($r) => [$r['id'], $r['size']])->values(),
            'capped' => $live->count() >= self::CAP,
        ]);
    }

    /** POST action=delete|restore|forever, ids[] */
    public function action(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The Studio is not installed on this server yet.');
        }
        $action = (string) $request->input('action');
        if (! in_array($action, ['delete', 'restore', 'forever'], true)) {
            return $this->fail('Unknown action.');
        }
        $ids = collect((array) $request->input('ids', []))->map(fn ($v) => (int) $v)->filter(fn ($v) => $v > 0)->unique()->values();
        if ($ids->isEmpty()) {
            return $this->fail('Pick at least one file.');
        }
        if ($ids->count() > 1000) {
            return $this->fail('Up to 1,000 files at a time.');
        }
        $uid = $this->uid();
        $files = StudioMedia::forUser($uid)->whereIn('id', $ids->all())->get();
        $uses = StudioMediaUses::forUser($uid);
        $done = 0;
        $bytes = 0;
        $skipped = [];

        foreach ($files as $m) {
            if ($action === 'delete') {
                if ($m->delete_status !== 'active') {
                    continue;
                }
                $block = StudioMediaUses::blocking($uses[$m->id] ?? []);
                if ($block) {
                    $skipped[] = ['id' => $m->id, 'name' => $m->name, 'why' => $block['label']];
                    continue;
                }
                $m->update(['delete_status' => 'deleted']);
            } elseif ($action === 'restore') {
                if ($m->delete_status !== 'deleted' || StudioMediaTrash::isPurged($m)) {
                    $skipped[] = ['id' => $m->id, 'name' => $m->name, 'why' => 'It was removed for good.'];
                    continue;
                }
                $m->update(['delete_status' => 'active']);
            } else {
                if ($m->delete_status !== 'deleted') {
                    $skipped[] = ['id' => $m->id, 'name' => $m->name, 'why' => 'Delete it first: only files in Recently deleted can be removed for good.'];
                    continue;
                }
                $why = StudioMediaTrash::keepReason($m, $uses);
                if (StudioMediaTrash::isPurged($m) || $why === null) {
                    StudioMediaTrash::purge($m, $uses);
                } else {
                    $skipped[] = ['id' => $m->id, 'name' => $m->name, 'why' => $why];
                    continue;
                }
            }
            $done++;
            $bytes += (int) $m->sizeBytes;
        }

        $verb = ['delete' => 'Deleted', 'restore' => 'Put back', 'forever' => 'Removed for good'][$action];
        $message = $verb . ' ' . $done . ' file' . ($done === 1 ? '' : 's') . ($skipped ? '; ' . count($skipped) . ' kept' : '') . '.';

        return $this->ok(['done' => $done, 'bytes' => $bytes, 'skipped' => $skipped], $message);
    }

    // ------------------------------------------------------------------

    private function filters(Request $request): array
    {
        return [
            'view' => array_key_exists((string) $request->query('view'), self::VIEWS) ? (string) $request->query('view') : 'all',
            'kind' => in_array($request->query('kind'), StudioMedia::KINDS, true) ? (string) $request->query('kind') : 'all',
            'source' => array_key_exists((string) $request->query('source'), StudioMedia::SOURCES) ? (string) $request->query('source') : 'all',
            'sort' => array_key_exists((string) $request->query('sort'), self::SORTS) ? (string) $request->query('sort') : 'new',
            'q' => trim(mb_substr((string) $request->query('q'), 0, 100)),
        ];
    }

    private function rows($query, string $sort): Collection
    {
        $query = match ($sort) {
            'old' => $query->orderBy('id'),
            'big' => $query->orderByDesc('sizeBytes')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };

        return $query->limit(self::CAP)->get();
    }

    private function fits(array $r, array $f): bool
    {
        if ($f['kind'] !== 'all' && $r['kind'] !== $f['kind']) {
            return false;
        }
        if ($f['source'] !== 'all' && $r['source'] !== $f['source']) {
            return false;
        }

        return $f['q'] === '' || mb_stripos((string) $r['name'], $f['q']) !== false;
    }

    private function row(StudioMedia $m, array $uses, bool $trashed = false): array
    {
        $needed = StudioMediaUses::needed($uses);
        $block = StudioMediaUses::blocking($uses);
        $lib = $m->toLibrary();
        // a deleted file is read with &trash=1 (until its bytes are removed for good)
        if ($trashed) {
            $lib['url'] = route('studio-media.file', ['id' => $m->id, 'trash' => 1]);
            $lib['thumb'] = $m->thumbPath ? route('studio-media.file', ['id' => $m->id, 'thumb' => 1, 'trash' => 1]) : ($m->kind === 'image' ? $lib['url'] : null);
        }

        return array_merge($lib, [
            'download' => $trashed ? null : route('studio-media.file', ['id' => $m->id, 'download' => 1]),
            'schedule' => ! $trashed && in_array($m->kind, ['video', 'image'], true) ? route('studio-scheduler.index', ['media' => $m->id]) : null,
            'uses' => $uses,
            'needed' => $needed,
            'blocked' => (bool) $block,
            'blockedWhy' => $block['label'] ?? null,
            'useLine' => $this->useLine($uses, $needed),
            'deleted' => $trashed,
            'deletedAt' => $trashed ? optional($m->updated_at)->format('M j, Y g:i A') : null,
            'goneOn' => $trashed ? StudioMediaTrash::goneOn($m)->format('M j, Y') : null,
        ]);
    }

    /** "In 2 projects · a post on its way", or what it was (posted, the latest export), or "Not used". */
    private function useLine(array $uses, bool $needed): string
    {
        $count = [];
        foreach ($uses as $u) {
            if ($needed && ! $u['needed']) {
                continue;
            }
            $count[$u['type']] = ($count[$u['type']] ?? 0) + 1;
        }
        $words = [
            'project' => fn ($n) => 'in ' . $n . ' project' . ($n === 1 ? '' : 's'),
            'scheduled' => fn ($n) => $n === 1 ? 'a post on its way' : $n . ' posts on their way',
            'draft' => fn ($n) => $n === 1 ? 'a draft post' : $n . ' draft posts',
            'retry' => fn ($n) => $n === 1 ? 'a post to retry' : $n . ' posts to retry',
            'library' => fn ($n) => 'in the Post library',
            'meet' => fn ($n) => 'a Meet recording',
            'meet-clip' => fn ($n) => 'a Meet clip',
            'posted' => fn ($n) => 'posted' . ($n > 1 ? ' ' . $n . ' times' : ''),
            'export' => fn ($n) => 'the latest export of a project',
            'library-photo' => fn ($n) => 'drawn for a library post',
        ];
        $parts = [];
        foreach ($count as $type => $n) {
            $parts[] = isset($words[$type]) ? $words[$type]($n) : $type;
        }
        if (! $parts) {
            return 'Not used';
        }
        $line = implode(' · ', $parts);

        return $needed ? ucfirst($line) : 'Not used (' . $line . ')';
    }
}
