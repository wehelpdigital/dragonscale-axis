<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LemonJuice > Settings' "Test with PayPal's Sandbox" switch (2026-12-29): each
 * PayPal checkout keeps the account it was made on (paypalMode live / sandbox),
 * so an order is always looked up and captured there even after the switch is
 * flipped, and a payment PayPal's Sandbox took (fake money) is a test payment
 * (isTest): marked Test, never logged into /ecom-orders and left out of every
 * money total. Payments made before have no mode: the account in use then.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meetly_payments')) {
            return;
        }

        Schema::table('meetly_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('meetly_payments', 'paypalMode')) {
                $table->string('paypalMode', 10)->nullable()->after('paypalOrderId');
            }
            if (! Schema::hasColumn('meetly_payments', 'isTest')) {
                $table->boolean('isTest')->default(false)->after('status');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('meetly_payments')) {
            return;
        }

        Schema::table('meetly_payments', function (Blueprint $table) {
            foreach (['paypalMode', 'isTest'] as $column) {
                if (Schema::hasColumn('meetly_payments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
