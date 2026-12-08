<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meetly module (2026-12-08): credits checkouts.
 *
 *   meetly_payments.credits  how many credits a "credits" checkout buys (itemType
 *                            plan | credits | hours); null for every other item.
 *                            1 credit = 1 person for 1 hour in a room of more than
 *                            10 people; priced from Meetly > Settings > Credits.
 *
 * Only adds the column, behind hasColumn, so it is safe on any host and touches
 * nothing that already exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('meetly_payments') && ! Schema::hasColumn('meetly_payments', 'credits')) {
            Schema::table('meetly_payments', function (Blueprint $table) {
                $table->unsignedInteger('credits')->nullable()->after('hours');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('meetly_payments') && Schema::hasColumn('meetly_payments', 'credits')) {
            Schema::table('meetly_payments', function (Blueprint $table) {
                $table->dropColumn('credits');
            });
        }
    }
};
