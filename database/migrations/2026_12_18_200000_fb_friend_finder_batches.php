<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Friend finder in batches, 2026-12-18 (App\Services\FbFriends). The user:
 * "the settings or friend finder process is set by batch meaning you create a batch name
 * it select the group, and then run it. (only one runs at a time). then the batch will
 * have its own animated reporting and flow so that it is presented well by batch and by
 * goal of the user."
 *
 *  fbf_batches      one batch: its name, the groups to read (from any company), who to
 *                   look for (words for the AI), its goal (new friends, friend requests
 *                   or followers reached, and how many), the AI score and followers it
 *                   needs, and where it is: draft | running (one at a time) | paused | done
 *  batchId          on fbf_people, fbf_scans and fbf_log: the batch they belong to
 *  fbf_scans.industryId  nullable now (the industries are no longer worked on)
 *
 * The industries worked on before (one per company) become batches, paused, with their
 * people and group reads, so nothing found or sent is lost. Guarded, so it is safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbf_people')) {
            return; // the friend finder itself is not installed
        }

        if (! Schema::hasTable('fbf_batches')) {
            Schema::create('fbf_batches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('name', 120);
                $table->string('goalKind', 12)->default('friends');         // friends | requests | reach | none
                $table->unsignedInteger('goalTarget')->nullable();
                $table->text('lookFor')->nullable();                        // who to look for: the AI reads this
                $table->json('groupIds')->nullable();                       // studio_fb_groups.id, from any company
                $table->unsignedTinyInteger('scoreMin')->nullable();        // null: the Settings' number
                $table->unsignedInteger('minFollowers')->nullable();        // null: the Settings' number
                $table->string('status', 12)->default('draft');             // draft | running | paused | done
                $table->dateTime('startedAt')->nullable();                  // first run
                $table->dateTime('lastRunAt')->nullable();
                $table->dateTime('pausedAt')->nullable();
                $table->dateTime('finishedAt')->nullable();
                $table->string('finishReason', 300)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'status']);
            });
        }

        foreach (['fbf_people', 'fbf_scans', 'fbf_log'] as $name) {
            if (! Schema::hasColumn($name, 'batchId')) {
                Schema::table($name, function (Blueprint $table) use ($name) {
                    $table->unsignedBigInteger('batchId')->nullable()->after($name === 'fbf_log' ? 'usersId' : 'industryId');
                    $table->index(['usersId', 'batchId']);
                });
            }
        }
        Schema::table('fbf_scans', function (Blueprint $table) {
            $table->unsignedBigInteger('industryId')->nullable()->change();
        });

        $this->adoptIndustries();
    }

    /** Each industry with people or group reads becomes a paused batch that keeps them. */
    private function adoptIndustries(): void
    {
        if (! Schema::hasTable('fbf_industries')) {
            return;
        }
        $now = now('Asia/Manila');
        foreach (DB::table('fbf_industries')->where('delete_status', 'active')->orderBy('id')->get() as $i) {
            $people = DB::table('fbf_people')->where('usersId', $i->usersId)->where('industryId', $i->id)->whereNull('batchId');
            $scans = DB::table('fbf_scans')->where('usersId', $i->usersId)->where('industryId', $i->id)->whereNull('batchId');
            if (! (clone $people)->exists() && ! (clone $scans)->exists()) {
                continue;
            }
            $picked = json_decode((string) $i->groupIds, true);
            $groups = is_array($picked) && $picked
                ? array_values(array_map('intval', $picked))
                : (Schema::hasTable('studio_fb_groups')
                    ? DB::table('studio_fb_groups')->where('usersId', $i->usersId)->where('brandId', $i->brandId)->where('delete_status', 'active')
                        ->where('membership', 'member')->where('status', '!=', 'removed')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all()
                    : []);
            $found = array_values(array_unique(array_merge($groups,
                (clone $scans)->distinct()->pluck('groupId')->map(fn ($v) => (int) $v)->all())));
            $first = (clone $scans)->min('startedAt') ?? (clone $people)->min('created_at');
            $id = DB::table('fbf_batches')->insertGetId([
                'usersId' => $i->usersId, 'name' => $i->name, 'goalKind' => 'none', 'goalTarget' => null, 'lookFor' => $i->lookFor,
                'groupIds' => json_encode($found), 'status' => 'paused', 'startedAt' => $first, 'pausedAt' => $now,
                'finishReason' => null, 'delete_status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ]);
            (clone $people)->update(['batchId' => $id]);
            (clone $scans)->update(['batchId' => $id]);
        }
    }

    public function down(): void
    {
        foreach (['fbf_people', 'fbf_scans', 'fbf_log'] as $name) {
            if (Schema::hasTable($name) && Schema::hasColumn($name, 'batchId')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropIndex(['usersId', 'batchId']);
                    $table->dropColumn('batchId');
                });
            }
        }
        Schema::dropIfExists('fbf_batches');
    }
};
