<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LemonJuice refunds in part (2026-12-31): how much of a payment was sent back, in its own currency
 * (refundedAmount). Part of it keeps the payment paid; all of it makes it refunded. Meetly takes back
 * the same share of what the payment gave.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meetly_payments')) {
            return;
        }

        if (! Schema::hasColumn('meetly_payments', 'refundedAmount')) {
            Schema::table('meetly_payments', function (Blueprint $table) {
                $table->decimal('refundedAmount', 12, 2)->nullable()->after('amountPhp');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('meetly_payments') && Schema::hasColumn('meetly_payments', 'refundedAmount')) {
            Schema::table('meetly_payments', function (Blueprint $table) {
                $table->dropColumn('refundedAmount');
            });
        }
    }
};
