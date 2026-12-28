<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales & Orders (2026-12-29): every sale of every business in one list (the user:
 * "a sales and order unified module that just shows for each sale which product
 * and service it is and what company").
 *
 *   sales_orders    one row per sale, copied from where it is made and kept in step
 *                   (App\Services\Sales\SalesLedger): LemonJuice (meetly_payments),
 *                   anee.io (as_orders), TouristGuide.ph's Gold Points (rg_gp_topups),
 *                   Salpakan Generals' web checkouts (games_payments) and its app-store
 *                   orders (games_orders), and the E-commerce stores (ecom_orders, less
 *                   the orders the businesses above log there). The source decides:
 *                   approving one here is done by its own business (a LemonJuice
 *                   storage pack is given by LemonJuice, a game item by the game).
 *   sales_sources   per source: when it was last read, how it went
 *
 * Statuses are the same for every business: pending (waiting for the money),
 * review (needs a person), paid, rejected, cancelled, expired, refunded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales_orders')) {
            Schema::create('sales_orders', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('source', 30);                   // lemonjuice | anee | touristguide | salpakan_web | salpakan_app | store
                $table->unsignedBigInteger('sourceId');
                $table->string('orderNo', 60)->nullable();
                $table->string('businessKey', 40);               // config('outreach.businesses') keys, or store
                $table->string('company', 100);
                $table->string('product', 100);
                $table->string('itemType', 30)->nullable();
                $table->string('itemTitle', 191)->nullable();
                $table->string('buyerName', 150)->nullable();
                $table->string('buyerEmail', 191)->nullable();
                $table->string('buyerRef', 100)->nullable();
                $table->decimal('amount', 15, 2)->default(0);
                $table->char('currency', 3)->default('PHP');
                $table->decimal('amountPhp', 15, 2)->nullable(); // in pesos, for the totals (null: no rate for its currency)
                $table->string('method', 20)->nullable();        // gcash | bank | paypal | google_play | steam | card | cod | other
                $table->unsignedBigInteger('payAccountId')->nullable();
                $table->string('payAccountLabel', 120)->nullable();
                $table->string('reference', 100)->nullable();
                $table->string('channel', 20);                   // web | app_store | store
                $table->string('status', 20);
                $table->string('sourceStatus', 40)->nullable();
                $table->string('aiVerdict', 12)->nullable();
                $table->boolean('isTest')->default(false);
                $table->dateTime('orderedAt')->nullable();
                $table->dateTime('paidAt')->nullable();
                $table->dateTime('decidedAt')->nullable();
                $table->dateTime('syncedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->unique(['source', 'sourceId']);
                $table->index(['status', 'orderedAt']);
                $table->index(['businessKey', 'orderedAt']);
                $table->index('orderedAt');
                $table->index('paidAt');
            });
        }

        if (! Schema::hasTable('sales_sources')) {
            Schema::create('sales_sources', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('sourceKey', 30)->unique();
                $table->dateTime('lastSyncAt')->nullable();     // the start of the last read that went through
                $table->dateTime('lastTriedAt')->nullable();
                $table->string('lastError', 500)->nullable();
                $table->unsignedInteger('rowCount')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_sources');
        Schema::dropIfExists('sales_orders');
    }
};
