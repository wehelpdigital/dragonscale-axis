<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LemonJuice in US dollars (2026-12-30): buyers outside the Philippines pay the plans, webinar time
 * and storage packs in US dollars with PayPal (prices in Meetly > Settings). A dollar payment keeps
 * what it is worth in pesos at that day's rate (amountPhp), so the money totals stay in pesos; a peso
 * payment leaves it empty and counts its own amount. Payments made before are all pesos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meetly_payments')) {
            return;
        }

        if (! Schema::hasColumn('meetly_payments', 'amountPhp')) {
            Schema::table('meetly_payments', function (Blueprint $table) {
                $table->decimal('amountPhp', 12, 2)->nullable()->after('amount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('meetly_payments') && Schema::hasColumn('meetly_payments', 'amountPhp')) {
            Schema::table('meetly_payments', function (Blueprint $table) {
                $table->dropColumn('amountPhp');
            });
        }
    }
};
