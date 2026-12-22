<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Salpakan Tactics! is called Salpakan Generals in DS AXIS from 2026-12-23 (config games.salpakan.name).
 * Its e-commerce store and the store name its orders and refunds carry move with it, so
 * /ecom-orders and the store list keep one store for the game. (The studio website's own entry,
 * "Salpak Generals!", is edited in Games > Website and is left as it is.)
 */
return new class extends Migration
{
    private const OLD = 'Salpakan Tactics!';

    private const NEW = 'Salpakan Generals';

    public function up(): void
    {
        $this->rename(self::OLD, self::NEW);
    }

    public function down(): void
    {
        $this->rename(self::NEW, self::OLD);
    }

    private function rename(string $from, string $to): void
    {
        if (Schema::hasTable('ecom_product_stores') && Schema::hasColumn('ecom_product_stores', 'storeName')
            && ! DB::table('ecom_product_stores')->where('storeName', $to)->exists()) {
            DB::table('ecom_product_stores')->where('storeName', $from)->update(['storeName' => $to]);
        }
        if (Schema::hasTable('ecom_order_items') && Schema::hasColumn('ecom_order_items', 'productStore')) {
            DB::table('ecom_order_items')->where('productStore', $from)->update(['productStore' => $to]);
        }
        if (Schema::hasTable('ecom_refund_requests') && Schema::hasColumn('ecom_refund_requests', 'storeName')) {
            DB::table('ecom_refund_requests')->where('storeName', $from)->update(['storeName' => $to]);
        }
    }
};
