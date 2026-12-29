<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales & Orders: a sale can be ignored (the user, 2026-12-29: "have an option to
 * ignore payments and put it in the tab for ignored status"). An ignored sale leaves
 * the lists, the counts, the sidebar's waiting number and the sales flows, and is
 * listed in the Ignored tab, where it can be brought back. It comes back by itself
 * when it is paid, refunded, or waits for a person again after it changed (a new
 * receipt): ignoredStatus keeps the status it had when it was ignored.
 *
 * These columns are not among the ones a business's read writes (SalesLedger::COLUMNS),
 * so reading the sale again never undoes them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales_orders') || Schema::hasColumn('sales_orders', 'ignoredAt')) {
            return;
        }
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dateTime('ignoredAt')->nullable()->after('decidedAt');
            $table->unsignedBigInteger('ignoredBy')->nullable()->after('ignoredAt');
            $table->string('ignoredStatus', 20)->nullable()->after('ignoredBy');
            $table->string('ignoreNote', 300)->nullable()->after('ignoredStatus');
            $table->index('ignoredAt');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('sales_orders') || ! Schema::hasColumn('sales_orders', 'ignoredAt')) {
            return;
        }
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropIndex(['ignoredAt']);
            $table->dropColumn(['ignoredAt', 'ignoredBy', 'ignoredStatus', 'ignoreNote']);
        });
    }
};
