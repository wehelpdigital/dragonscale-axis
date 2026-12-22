<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-23: the numbers of the group and profile shares are read again.
 * The user: "also data in group campaign is wrong. it says i have 102 commments and 154
 * reactions but i don't have it when i checked in the group it shared. there's something wrong".
 *
 * Facebook shows no numbers at all under a post nobody reacted to or commented on. The Sharer
 * extension (1.11.0 and older) then read the rest of the page (the group's other posts, the
 * side column), so a share could get another post's numbers and, since 1.11.0, its comments
 * and people. 1.11.1 reads only the post itself (StudioGroupShares::READS_AGENT); older ones
 * are no longer given numbers to read.
 *
 * Every share's numbers read so far are put aside (metrics.before, with metrics.reread = when)
 * and read again by 1.11.1: the campaign's shares first, then the other group shares, then the
 * profile shares (within the sharing hours and the day's reads, as always). The comments and
 * people kept so far are set aside (delete_status 'deleted'); a new read brings back the ones
 * that are really under the post.
 *
 * Safe to run twice: a share already set aside (metrics.reread) is left alone.
 * down() puts the old numbers back (the comments stay set aside: they cannot be told apart).
 */
return new class extends Migration
{
    private const TABLES = ['studio_group_shares' => 'published', 'studio_profile_shares' => 'shared'];

    public function up(): void
    {
        $now = Carbon::now('Asia/Manila');
        foreach (self::TABLES as $table => $live) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'metrics') || ! Schema::hasColumn($table, 'nextMetricsAt')) {
                continue;
            }
            $removed = Schema::hasColumn($table, 'removedAt');
            $campaign = Schema::hasColumn($table, 'campaignId');
            DB::table($table)->whereNotNull('metrics')->orderBy('id')->chunkById(200, function ($rows) use ($table, $live, $removed, $campaign, $now) {
                foreach ($rows as $r) {
                    $m = json_decode((string) $r->metrics, true);
                    if (! is_array($m) || isset($m['reread'])) {
                        continue;
                    }
                    $read = array_intersect_key($m, array_flip(['reactions', 'comments', 'shares', 'views', 'day', 'kinds', 'detailsAt']));
                    if (! $read) {
                        continue;
                    }
                    $canRead = $r->status === $live && $r->permalink && ($r->delete_status ?? 'active') === 'active'
                        && ! ($removed && $r->removedAt);
                    // the campaign's shares first, then the other group shares, then the profile shares
                    $first = $campaign && $r->campaignId ? 3 : ($table === 'studio_group_shares' ? 2 : 1);
                    DB::table($table)->where('id', $r->id)->update([
                        'metrics' => json_encode(['reread' => $now->format('Y-m-d H:i:s'), 'before' => $m]),
                        'metricsReads' => 0,
                        'nextMetricsAt' => $canRead ? $now->copy()->subDays($first)->format('Y-m-d H:i:s') : $r->nextMetricsAt,
                    ]);
                }
            });
        }
        if (Schema::hasTable('studio_share_engagements')) {
            DB::table('studio_share_engagements')->where('delete_status', 'active')
                ->update(['delete_status' => 'deleted', 'updated_at' => $now->format('Y-m-d H:i:s')]);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'metrics')) {
                continue;
            }
            DB::table($table)->whereNotNull('metrics')->orderBy('id')->chunkById(200, function ($rows) use ($table) {
                foreach ($rows as $r) {
                    $m = json_decode((string) $r->metrics, true);
                    if (! is_array($m) || ! isset($m['reread'], $m['before']) || isset($m['reactions']) || isset($m['comments'])) {
                        continue;
                    }
                    DB::table($table)->where('id', $r->id)->update(['metrics' => json_encode($m['before'])]);
                }
            });
        }
    }
};
