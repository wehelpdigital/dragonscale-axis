<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The desktop app writes the page texts that are kept in a database (anee.io): every changed page with
 * what it was before, for Undo. And the things it called "not possible" because the text is in the
 * database are to try again: now they are possible.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_settings') && !Schema::hasTable('seo_page_changes')) {
            Schema::create('seo_page_changes', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('usersId')->index();
                $t->unsignedBigInteger('siteId');
                $t->unsignedBigInteger('runId')->nullable();
                $t->json('itemIds')->nullable();                  // the things to do it was for
                $t->string('store', 20);                          // anee
                $t->unsignedBigInteger('pageId');
                $t->string('url', 500);
                $t->string('title', 255)->nullable();
                $t->boolean('isNew')->default(false);
                $t->longText('before')->nullable();
                $t->longText('after')->nullable();
                $t->json('sources')->nullable();                  // web pages the facts were checked on
                $t->string('appliedBy', 80)->nullable();
                $t->dateTime('appliedAt')->nullable();
                $t->dateTime('undoneAt')->nullable();
                $t->string('undoneBy', 80)->nullable();
                $t->enum('delete_status', ['active', 'deleted'])->default('active');
                $t->timestamps();
                $t->index(['siteId', 'appliedAt']);
            });
        }
        if (Schema::hasTable('seo_sites') && Schema::hasTable('seo_plan_items') && Schema::hasColumn('seo_plan_items', 'agentState')) {
            $anee = DB::table('seo_sites')->where('businessKey', 'anee')->pluck('id')->all();
            DB::table('seo_plan_items')->whereIn('siteId', $anee ?: [0])->where('status', 'todo')->where('agentState', 'not_possible')->where('agentNote', 'like', '%database%')
                ->update(['agentState' => null, 'agentNote' => null, 'agentAt' => null, 'agentTries' => 0, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_page_changes');
    }
};
