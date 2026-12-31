<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales & Orders shows partial refunds (the user, 2026-12-31: "make Sales & Orders show
 * partial refunds too"): what was sent back of a sale that stays paid, in the sale's own
 * currency (refundedAmount) and in pesos (refundedPhp, null when the sale has no peso
 * value). A LemonJuice payment refunded in part, or a store order refunded in part in
 * E-commerce › Refunds, is a paid sale worth the rest: the totals count what was kept.
 * A sale refunded in full is "refunded" as before, and these stay empty.
 *
 * Written by the businesses' reads (SalesLedger::COLUMNS), like the amount itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales_orders') || Schema::hasColumn('sales_orders', 'refundedAmount')) {
            return;
        }
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->decimal('refundedAmount', 15, 2)->nullable()->after('amountPhp');
            $table->decimal('refundedPhp', 15, 2)->nullable()->after('refundedAmount');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('sales_orders') || ! Schema::hasColumn('sales_orders', 'refundedAmount')) {
            return;
        }
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropColumn(['refundedAmount', 'refundedPhp']);
        });
    }
};
