<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Things to do that are settings in the admin's accounts, done by DS AXIS itself
 * (Services\Accounts\AccountWork): Google Analytics through Google's Admin API, the tracked keywords in
 * DS AXIS and in the site's Ubersuggest project. seo_account_changes keeps each change with what was
 * there before, for Undo. On a thing: acctState (asked | working | done | person | failed | not_mine |
 * undone), acctNote (what DS AXIS did, or why not), acctSteps (what is left for the admin), acctAt,
 * acctTries.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_account_changes')) {
            Schema::create('seo_account_changes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('siteId');
                $table->unsignedBigInteger('itemId')->nullable();
                $table->string('service', 20);   // ga | axis | ubersuggest
                $table->string('op', 40);
                $table->string('target', 255)->nullable();
                $table->string('label', 255);
                $table->longText('before')->nullable();
                $table->longText('after')->nullable();
                $table->string('appliedBy', 80)->nullable();
                $table->timestamp('appliedAt')->nullable();
                $table->timestamp('undoneAt')->nullable();
                $table->string('undoneBy', 80)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'itemId']);
                $table->index(['siteId', 'service']);
            });
        }
        if (Schema::hasTable('seo_plan_items') && !Schema::hasColumn('seo_plan_items', 'acctState')) {
            Schema::table('seo_plan_items', function (Blueprint $t) {
                $t->string('acctState', 20)->nullable();
                $t->text('acctNote')->nullable();
                $t->longText('acctSteps')->nullable();
                $t->timestamp('acctAt')->nullable();
                $t->unsignedTinyInteger('acctTries')->default(0);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_account_changes');
        if (Schema::hasTable('seo_plan_items') && Schema::hasColumn('seo_plan_items', 'acctState')) {
            Schema::table('seo_plan_items', fn (Blueprint $t) => $t->dropColumn(['acctState', 'acctNote', 'acctSteps', 'acctAt', 'acctTries']));
        }
    }
};
