<?php

use App\Models\StudioPostTarget;
use App\Services\Studio\StudioGroupShares;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-30 / 31: the posts' and shares' numbers that were never read are read now.
 * The user: "not all posts that i have are counted correctly and being updated because my latest
 * posts are not really there", then "cant we use the extension to check these".
 *
 * - The posts on the Facebook profile (fbprofile) of the last 60 days: the Sharer extension reads
 *   their numbers on Facebook from now on (StudioProfilePostReads). The ones with their own link
 *   are due now (within the sharing hours and the day's reads); the ones whose link the extension
 *   could not read when it posted them (an ext-N id, a link to facebook.com/me) are looked for on
 *   the profile by their words (extension 1.20.0), and only the ones with too few words say so.
 * - The group shares and profile shares of the last 60 days that went up without their own link,
 *   never read: looked for by their words now (the group's "your posts", or the profile).
 * - The Facebook Page photo and words posts that Meta refused ("requires the
 *   'pages_read_user_content' permission"): read again now, without it (StudioInsights::facebook).
 *
 * Safe to run twice. down() changes nothing back (the old notes said there were no numbers).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_post_targets') || ! Schema::hasColumn('studio_post_targets', 'metricsNote')) {
            return;
        }
        $now = Carbon::now('Asia/Manila');
        $at = $now->format('Y-m-d H:i:s');
        $since = $now->copy()->subDays(60)->format('Y-m-d H:i:s');
        $live = fn (string $platform) => DB::table('studio_post_targets')->where('platform', $platform)->where('status', 'published')
            ->where('delete_status', 'active')->where('publishedAt', '>=', $since);
        // metrics is a JSON column: looked at here, not in SQL (MySQL does not compare it with a string as text)
        $none = fn ($metrics) => ! is_array($m = json_decode((string) $metrics, true)) || $m === [];

        // read by the extension, unless it has numbers already (read by this code); the newest first, before
        // the shares (the extension takes the earliest due)
        $i = 0;
        foreach ($live('fbprofile')->orderByDesc('publishedAt')->orderByDesc('id')->get(['id', 'externalId', 'externalUrl', 'metrics']) as $r) {
            if (! $none($r->metrics)) {
                continue;
            }
            $due = $now->copy()->subMinutes(10)->addSeconds($i++)->format('Y-m-d H:i:s');
            $linked = ! str_starts_with((string) $r->externalId, 'ext-') && preg_match('#^https://([a-z0-9-]+\.)?facebook\.com/\S+$#i', (string) $r->externalUrl);
            $t = $linked ? null : StudioPostTarget::with('post')->find($r->id);
            $words = $t && StudioGroupShares::findable($t->captionText());
            DB::table('studio_post_targets')->where('id', $r->id)->update($linked
                ? ['metricsNextAt' => $due, 'metricsNote' => 'Its numbers are read on Facebook by the Sharer extension (3 hours after it went out, then on the days set for reading numbers).']
                : ($words ? ['metricsNextAt' => $due, 'metricsNote' => 'Its own link was not read when it was posted, so the Sharer extension looks for it on your profile by its words (3 hours after it went out, then on the days set for reading numbers).']
                    : ['metricsNextAt' => null, 'metricsNote' => 'The extension could not read this post\'s own link when it posted it, and it has too few words to be found on your profile by them, so its numbers cannot be read.']));
        }

        $live('facebook')->where('metricsNote', 'like', '%pages_read_user_content%')->update(['metricsNextAt' => $at]);

        // the shares that went up without their own link and were never read
        $shares = [
            'studio_group_shares' => ['status' => 'published', 'words' => 'text', 'when' => 'publishedAt'],
            'studio_profile_shares' => ['status' => 'shared', 'words' => 'caption', 'when' => 'sharedAt'],
        ];
        foreach ($shares as $table => $c) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'nextMetricsAt') || ! Schema::hasColumn($table, 'permalink')) {
                continue;
            }
            $q = DB::table($table)->where('status', $c['status'])->where('delete_status', 'active')->whereNull('permalink')->whereNull('nextMetricsAt')
                ->where(fn ($q) => $q->whereNull('metricsReads')->orWhere('metricsReads', 0))
                ->where(fn ($q) => $q->where($c['when'], '>=', $since)->orWhere(fn ($q) => $q->whereNull($c['when'])->where('sharedAt', '>=', $since)));
            if ($table === 'studio_group_shares' && Schema::hasColumn($table, 'removedAt')) {
                $q->whereNull('removedAt');
            }
            foreach ($q->orderBy('id')->get(['id', $c['words'] . ' as words']) as $r) {
                if (StudioGroupShares::findable($r->words)) {
                    DB::table($table)->where('id', $r->id)->update(['nextMetricsAt' => $at]);
                }
            }
        }
    }

    public function down(): void
    {
        // nothing to put back
    }
};
