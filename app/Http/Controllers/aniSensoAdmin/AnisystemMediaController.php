<?php

namespace App\Http\Controllers\aniSensoAdmin;

use App\Http\Controllers\Controller;
use App\Support\AneeEmoji;
use App\Support\AniSensoTechnician;
use App\Support\AnisystemMedia;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\Facades\DataTables;

/**
 * Member media still kept here (2026-12-14):
 *
 *  - Reels & Stories: the public reels on the community wall, to moderate.
 *  - Collab Room: one season's room (chat, recordings, board pages), read and
 *    answered from that season's Schedule Manager page.
 *
 * The Gallery, Drawings, Notes, Maps and Collab Rooms lists were removed on
 * 2026-12-14: each season's own Schedule Manager page shows the same things.
 * Their tables are untouched.
 *
 * Removal everywhere is deleteStatus = 0, the way the whole app removes
 * things: the row stays, the app stops showing it, and nothing is destroyed
 * by an operator's mis-click.
 */
class AnisystemMediaController extends Controller
{
    // =====================================================================
    // Reels and stories
    // =====================================================================

    public function reels()
    {
        return view('aniSensoAdmin.media.reels');
    }

    public function reelsData(Request $request)
    {
        try {
            $query = DB::table('as_community_wall_posts as p')
                ->leftJoin('anisystem_users as u', 'u.id', '=', 'p.authorUserId')
                ->where('p.deleteStatus', 1)
                ->where('p.isReel', 1)
                ->selectRaw("
                    p.id, p.body, p.videoPath, p.videoPoster, p.imagePath, p.durationSec, p.audioTitle,
                    p.isRestricted, p.created_at,
                    TRIM(CONCAT(COALESCE(u.firstName,''), ' ', COALESCE(u.lastName,''))) as clientName,
                    u.email as clientEmail,
                    (SELECT COUNT(*) FROM as_community_wall_comments c WHERE c.wallPostId = p.id AND c.deleteStatus = 1) as comments,
                    (SELECT COUNT(*) FROM as_community_reactions r WHERE r.targetType = 'wallpost' AND r.targetId = p.id) as reactions
                ");

            $this->applyCommonFilters($query, $request, 'p.created_at', [
                'p.body', 'u.firstName', 'u.lastName', 'u.email', 'p.audioTitle',
            ]);

            if ($request->query('restricted') === 'yes') {
                $query->where('p.isRestricted', 1);
            }

            return DataTables::query($query)
                ->addColumn('videoUrl', fn ($row) => AnisystemMedia::url($row->videoPath))
                ->addColumn('posterUrl', fn ($row) => AnisystemMedia::url($row->videoPoster ?: $row->imagePath))
                ->editColumn('created_at', fn ($row) => $this->when($row->created_at))
                ->orderColumn('created_at', 'p.created_at $1')
                ->make(true);
        } catch (\Exception $e) {
            Log::error('AniSystem reels list failed: ' . $e->getMessage());

            return response()->json(['error' => 'Could not load the reels.'], 500);
        }
    }

    /** Take a reel down, and its comments with it. */
    public function reelDestroy(Request $request)
    {
        try {
            $id = (int) $request->query('id');
            $post = DB::table('as_community_wall_posts')->where('id', $id)->where('deleteStatus', 1)->first();
            if (! $post) {
                return response()->json(['success' => false, 'message' => 'Already gone.'], 404);
            }
            DB::transaction(function () use ($id) {
                DB::table('as_community_wall_comments')->where('wallPostId', $id)->update(['deleteStatus' => 0]);
                DB::table('as_community_wall_posts')->where('id', $id)->update(['deleteStatus' => 0]);
            });

            return response()->json(['success' => true, 'message' => 'Reel removed.']);
        } catch (\Exception $e) {
            Log::error('AniSystem reel removal failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not remove that reel.'], 500);
        }
    }

    // =====================================================================
    // Collab Room
    // =====================================================================

    /** One room: who said what, what was recorded, what the board holds. */
    public function roomShow(Request $request)
    {
        try {
            $id = (int) $request->query('id');
            $schedule = DB::table('as_cropping_schedules as s')
                ->leftJoin('anisystem_users as u', 'u.id', '=', 's.anisystemUserId')
                ->where('s.id', $id)->where('s.deleteStatus', 1)
                ->selectRaw("s.id, s.title, TRIM(CONCAT(COALESCE(u.firstName,''),' ',COALESCE(u.lastName,''))) as clientName, u.email as clientEmail")
                ->first();
            if (! $schedule) {
                return response()->json(['success' => false, 'message' => 'That season is gone.'], 404);
            }

            $chat = DB::table('as_schedule_messages as m')
                ->leftJoin('anisystem_users as u', 'u.id', '=', 'm.userId')
                ->where('m.scheduleId', $id)->where('m.deleteStatus', 1)
                ->orderByDesc('m.id')->limit(60)
                ->selectRaw("m.id, m.userId, m.body, m.imagePath, m.created_at, TRIM(CONCAT(COALESCE(u.firstName,''),' ',COALESCE(u.lastName,''))) as who")
                ->get()->reverse()->values();

            $recordings = DB::table('as_team_recordings as r')
                ->leftJoin('anisystem_users as u', 'u.id', '=', 'r.userId')
                ->where('r.scheduleId', $id)->where('r.deleteStatus', 1)
                ->orderByDesc('r.id')->limit(30)
                ->selectRaw("r.id, r.kind, r.title, r.path, r.poster, r.seconds, r.created_at, TRIM(CONCAT(COALESCE(u.firstName,''),' ',COALESCE(u.lastName,''))) as who")
                ->get();

            $pages = DB::table('as_schedule_board_pages')->where('scheduleId', $id)
                ->orderBy('page')->get(['id', 'page', 'orientation', 'updated_at']);

            return response()->json(['success' => true, 'data' => [
                'title' => $schedule->title,
                'clientName' => trim((string) $schedule->clientName) ?: null,
                'clientEmail' => $schedule->clientEmail,
                'chat' => $chat->map(fn ($m) => [
                    'id' => (int) $m->id,
                    'who' => trim((string) $m->who) ?: 'Someone',
                    'body' => (string) $m->body,
                    // The room carries Anee's faces too — the team asks her
                    // in here — so a message is rendered the way the client
                    // sees it rather than as the shortcodes underneath.
                    'bodyHtml' => AneeEmoji::body((string) $m->body),
                    'mine' => (int) $m->userId === AniSensoTechnician::id(),
                    'photo' => AnisystemMedia::url($m->imagePath),
                    'at' => $this->when($m->created_at, 'M j, g:i A'),
                ]),
                'recordings' => $recordings->map(fn ($r) => [
                    'id' => (int) $r->id,
                    'kind' => (string) $r->kind,
                    'title' => (string) ($r->title ?: 'Untitled'),
                    'who' => trim((string) $r->who) ?: null,
                    'url' => AnisystemMedia::url($r->path),
                    'poster' => AnisystemMedia::url($r->poster),
                    'seconds' => (int) $r->seconds,
                    'at' => $this->when($r->created_at),
                ]),
                'pages' => $pages->map(fn ($p) => [
                    'page' => (int) $p->page,
                    'orientation' => (string) $p->orientation,
                    'at' => $this->when($p->updated_at),
                ]),
            ]]);
        } catch (\Exception $e) {
            Log::error('AniSystem room read failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not read that room.'], 500);
        }
    }

    /**
     * Say something in a season's Collab Room, as the technician.
     *
     * The room belongs to the client and their team, and this writes the same
     * row their app writes — so it lands in the room itself, where the people
     * it is for are already looking, rather than in an email none of them
     * opens.
     *
     * It is signed by the console's own technician account, not by whoever
     * happens to own the season, so the name against it in their app is true.
     */
    public function roomMessagePost(Request $request)
    {
        $id = (int) $request->query('id');
        $said = trim((string) $request->input('body', ''));

        if ($said === '') {
            return response()->json(['success' => false, 'message' => 'Nothing was written.'], 422);
        }
        if (mb_strlen($said) > 4000) {
            return response()->json(['success' => false, 'message' => 'That is too long for one message.'], 422);
        }

        $season = DB::table('as_cropping_schedules')->where('id', $id)->where('deleteStatus', 1)->first(['id']);
        if (! $season) {
            return response()->json(['success' => false, 'message' => 'That season is gone.'], 404);
        }

        $now = now();
        $newId = DB::table('as_schedule_messages')->insertGetId([
            'scheduleId' => $id,
            'userId' => AniSensoTechnician::id(),
            'body' => $said,
            'deleteStatus' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json(['success' => true, 'message' => 'Said.', 'data' => [
            'id' => $newId,
            'who' => AniSensoTechnician::name(),
            'body' => $said,
            'bodyHtml' => AneeEmoji::body($said),
            'photo' => null,
            'at' => $this->when($now, 'M j, g:i A'),
            'mine' => true,
        ]]);
    }

    public function roomMessageDestroy(Request $request)
    {
        return $this->softRemove('as_schedule_messages', (int) $request->query('id'), 'Message removed.');
    }

    public function roomRecordingDestroy(Request $request)
    {
        return $this->softRemove('as_team_recordings', (int) $request->query('id'), 'Recording removed.');
    }

    // =====================================================================
    // Shared
    // =====================================================================

    /** Search and a date range. */
    private function applyCommonFilters($query, Request $request, string $dateColumn, array $searchable): void
    {
        if ($request->filled('searchFilter')) {
            $s = trim((string) $request->searchFilter);
            $query->where(function ($w) use ($s, $searchable) {
                foreach ($searchable as $i => $col) {
                    $i === 0 ? $w->where($col, 'like', "%{$s}%") : $w->orWhere($col, 'like', "%{$s}%");
                }
            });
        }
        if ($request->filled('from')) {
            $query->where($dateColumn, '>=', Carbon::parse($request->from, 'Asia/Manila')->startOfDay());
        }
        if ($request->filled('to')) {
            $query->where($dateColumn, '<=', Carbon::parse($request->to, 'Asia/Manila')->endOfDay());
        }
    }

    private function when($value, string $format = 'M j, Y g:i A'): string
    {
        return $value ? Carbon::parse($value)->timezone('Asia/Manila')->format($format) : '—';
    }

    /** The app's own way of removing something: hidden, not destroyed. */
    private function softRemove(string $table, int $id, string $message)
    {
        try {
            $row = DB::table($table)->where('id', $id)->where('deleteStatus', 1)->first();
            if (! $row) {
                return response()->json(['success' => false, 'message' => 'Already gone.'], 404);
            }
            DB::table($table)->where('id', $id)->update(['deleteStatus' => 0]);

            return response()->json(['success' => true, 'message' => $message]);
        } catch (\Exception $e) {
            Log::error('AniSystem media removal failed (' . $table . '): ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Could not remove that.'], 500);
        }
    }
}
