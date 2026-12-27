<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-27: Facebook > Group manager > Group finder. Finding and joining
 * groups (StudioGroupFinder) runs in batches: each batch is for one company, with its
 * own search words and its own settings (joins and searches a day, the random wait,
 * the requirements, words to skip, the AI's answers and "About me", how often the
 * words are searched again). Before, the search words were per company and the
 * settings one set for all companies (studio_share_settings.join*).
 *
 *  studio_group_finder_batches   the batches
 *  studio_group_searches         + batchId: the batch a search word belongs to
 *  studio_fb_groups              + finderBatchId: the batch that found the group (or joins it)
 *
 * What was there before goes to anee.io, as the admin asked ("all existing and previous
 * batches ... goes to anee.io"): per admin one anee.io batch "Earlier search words" with
 * the old settings, every search word of every company in it (now anee.io's), and the
 * groups the finder found or was asked to join under it. Those groups stay on the
 * company lists they were added to. The old settings columns stay, unread (joinNextAt
 * is now the account's own wait: after Facebook refused a join, and between any two steps).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_group_finder_batches')) {
            Schema::create('studio_group_finder_batches', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('brandId')->index();
                $table->string('name', 120);
                $table->string('status', 10)->default('draft')->index();   // draft | running | paused | done
                $table->unsignedTinyInteger('dailyMax')->default(3);         // joins a day
                $table->unsignedTinyInteger('searchesPerDay')->default(2);
                $table->unsignedSmallInteger('gapMin')->default(45);         // minutes between its steps (random)
                $table->unsignedSmallInteger('gapMax')->default(150);
                $table->unsignedInteger('minMembers')->default(1000);
                $table->unsignedInteger('maxMembers')->nullable();
                $table->string('privacy', 10)->default('any');              // any | public | private
                $table->unsignedSmallInteger('minPostsWeek')->default(1);
                $table->string('skipWords', 500)->nullable();
                $table->boolean('answer')->default(true);                    // the AI answers the groups' questions
                $table->text('about')->nullable();                           // "About me", the only facts for the answers
                $table->unsignedSmallInteger('repeatDays')->default(7);      // the words again after N days; 0: once, then it finishes
                $table->dateTime('nextAt')->nullable();                      // its next step not before
                $table->dateTime('startedAt')->nullable();
                $table->dateTime('pausedAt')->nullable();
                $table->dateTime('finishedAt')->nullable();
                $table->dateTime('lastRunAt')->nullable();                   // its last step (the batches take turns)
                $table->string('finishReason', 255)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }
        if (Schema::hasTable('studio_group_searches') && ! Schema::hasColumn('studio_group_searches', 'batchId')) {
            Schema::table('studio_group_searches', function (Blueprint $table) {
                $table->unsignedBigInteger('batchId')->nullable()->index();
            });
        }
        if (Schema::hasTable('studio_fb_groups') && ! Schema::hasColumn('studio_fb_groups', 'finderBatchId')) {
            Schema::table('studio_fb_groups', function (Blueprint $table) {
                $table->unsignedBigInteger('finderBatchId')->nullable()->index();
            });
        }

        $this->moveToAnee();
    }

    /** The search words and settings from before batches: one anee.io batch per admin. */
    private function moveToAnee(): void
    {
        if (! Schema::hasTable('studio_group_searches') || ! Schema::hasColumn('studio_fb_groups', 'joinStatus') || ! Schema::hasTable('studio_brands')) {
            return;
        }
        $now = Carbon::now('Asia/Manila');
        $anee = DB::table('studio_brands')->where('brandKey', 'aneeio')->orderByRaw("delete_status = 'active' desc")->orderBy('id')->value('id');
        $fallback = DB::table('studio_brands')->where('delete_status', 'active')->orderBy('id')->value('id');
        $finderGroups = fn ($q) => $q->where(fn ($q) => $q->where('source', 'finder')->orWhereNotNull('joinStatus'));

        $users = DB::table('studio_group_searches')->whereNull('batchId')->distinct()->pluck('usersId')
            ->merge(DB::table('studio_fb_groups')->whereNull('finderBatchId')->where($finderGroups)->distinct()->pluck('usersId'))
            ->map(fn ($u) => (int) $u)->unique()->values();

        foreach ($users as $uid) {
            $brandId = $anee ?: (DB::table('studio_group_searches')->where('usersId', $uid)->orderBy('id')->value('brandId') ?: $fallback);
            if (! $brandId) {
                continue;
            }
            $s = Schema::hasColumn('studio_share_settings', 'joinEnabled') ? DB::table('studio_share_settings')->where('usersId', $uid)->first() : null;
            $get = fn (string $k, $default) => $s && isset($s->{$k}) && $s->{$k} !== null ? $s->{$k} : $default;
            $min = max(20, min(600, (int) $get('joinGapMin', 45)));
            $words = DB::table('studio_group_searches')->where('usersId', $uid)->where('delete_status', 'active')->where('status', 'active')->exists();
            $waiting = DB::table('studio_fb_groups')->where('usersId', $uid)->where('delete_status', 'active')->whereIn('joinStatus', ['queued', 'joining'])->exists();
            $on = (bool) $get('joinEnabled', true) && ($words || $waiting);
            $privacy = (string) $get('joinPrivacy', 'any');

            $id = DB::table('studio_group_finder_batches')->insertGetId([
                'usersId' => $uid,
                'brandId' => (int) $brandId,
                'name' => 'Earlier search words',
                'status' => $on ? 'running' : 'paused',
                'dailyMax' => max(1, min(10, (int) $get('joinDailyMax', 3))),
                'searchesPerDay' => max(1, min(6, (int) $get('joinSearchesPerDay', 2))),
                'gapMin' => $min,
                'gapMax' => max($min, min(720, (int) $get('joinGapMax', 150))),
                'minMembers' => max(0, (int) $get('joinMinMembers', 1000)),
                'maxMembers' => $get('joinMaxMembers', null) ? (int) $get('joinMaxMembers', null) : null,
                'privacy' => in_array($privacy, ['public', 'private'], true) ? $privacy : 'any',
                'minPostsWeek' => max(0, (int) $get('joinMinPostsWeek', 1)),
                'skipWords' => $get('joinSkipWords', null),
                'answer' => (bool) $get('joinAnswer', true),
                'about' => $get('joinAbout', null),
                'repeatDays' => 7,
                'nextAt' => $get('joinNextAt', null),
                'startedAt' => $on ? $now : null,
                'pausedAt' => $on ? null : $now,
                'delete_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            // every search word (removed ones too, for their history) is now anee.io's, in this batch
            DB::table('studio_group_searches')->where('usersId', $uid)->whereNull('batchId')->update(['batchId' => $id, 'brandId' => (int) $brandId]);
            DB::table('studio_fb_groups')->where('usersId', $uid)->whereNull('finderBatchId')->where($finderGroups)->update(['finderBatchId' => $id]);
        }
    }

    public function down(): void
    {
        // (the search words keep anee.io as their company)
        if (Schema::hasColumn('studio_fb_groups', 'finderBatchId')) {
            Schema::table('studio_fb_groups', function (Blueprint $table) {
                $table->dropIndex(['finderBatchId']);
                $table->dropColumn('finderBatchId');
            });
        }
        if (Schema::hasColumn('studio_group_searches', 'batchId')) {
            Schema::table('studio_group_searches', function (Blueprint $table) {
                $table->dropIndex(['batchId']);
                $table->dropColumn('batchId');
            });
        }
        Schema::dropIfExists('studio_group_finder_batches');
    }
};
