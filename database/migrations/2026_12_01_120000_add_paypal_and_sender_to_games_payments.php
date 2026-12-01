<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The web checkout pays two ways (2026-12-01):
 *
 *   GCash   as before (a receipt the AI reads), and now the buyer also says which
 *           number sent it (senderNumber) and, if they like, the name on it
 *           (senderName), so a person can find the money in the GCash wallet.
 *   PayPal  the website sends the buyer to PayPal; this app creates the PayPal
 *           order (paypalOrderId), captures it when they come back
 *           (paypalCaptureId), and keeps what was charged (paypalAmount in
 *           paypalCurrency) and who paid (paypalPayer, their PayPal email).
 *           paypalCheckedAt: when the scheduler last asked PayPal about an order
 *           the buyer never came back from.
 *
 * games_orders.paymentMethod: how a web order from the game was paid (gcash or
 * paypal), so Sales can tell them apart. Additive: existing rows keep null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games_payments', function (Blueprint $table) {
            $table->string('senderNumber', 20)->nullable()->after('refNumber');
            $table->string('senderName', 100)->nullable()->after('senderNumber');
            $table->string('paypalOrderId', 40)->nullable()->index()->after('senderName');
            $table->string('paypalCaptureId', 40)->nullable()->after('paypalOrderId');
            $table->string('paypalPayer', 255)->nullable()->after('paypalCaptureId');
            $table->decimal('paypalAmount', 15, 2)->nullable()->after('paypalPayer');
            $table->string('paypalCurrency', 3)->nullable()->after('paypalAmount');
            $table->dateTime('paypalCheckedAt')->nullable()->after('paypalCurrency');
        });

        Schema::table('games_orders', function (Blueprint $table) {
            $table->string('paymentMethod', 20)->nullable()->after('storeOrderId');
        });
    }

    public function down(): void
    {
        Schema::table('games_orders', function (Blueprint $table) {
            $table->dropColumn('paymentMethod');
        });

        Schema::table('games_payments', function (Blueprint $table) {
            $table->dropIndex(['paypalOrderId']);
            $table->dropColumn(['senderNumber', 'senderName', 'paypalOrderId', 'paypalCaptureId', 'paypalPayer', 'paypalAmount', 'paypalCurrency', 'paypalCheckedAt']);
        });
    }
};
