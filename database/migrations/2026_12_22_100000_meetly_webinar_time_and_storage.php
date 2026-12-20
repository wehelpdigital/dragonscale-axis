<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Meetly module (2026-12-22): the new price list. Free is 1-on-1 with 600
 * minutes a month, Starter is PHP 199, webinar time is PHP 150 for 2 hours, and
 * extra storage is priced in pesos.
 *
 *   meetly_payments.storagePack, storageMb  what a "storage" checkout buys
 *   meetly_settings                         the saved plans take the new numbers (names and storage stay as
 *                                           saved); the saved credits and hour pack go, they are sold no more
 *
 * Only adds columns, behind hasColumn, so it is safe on any host.
 */
return new class extends Migration
{
    private const NEW_NUMBERS = [
        'free' => ['maxParticipants' => 2, 'maxMeetingMinutes' => 1440, 'monthlyMinutes' => 600],
        'starter' => ['price' => 199, 'yearlyPrice' => 1990, 'maxParticipants' => 10, 'maxMeetingMinutes' => 1440, 'monthlyMinutes' => 0],
    ];

    public function up(): void
    {
        if (Schema::hasTable('meetly_payments') && ! Schema::hasColumn('meetly_payments', 'storagePack')) {
            Schema::table('meetly_payments', function (Blueprint $table) {
                $table->string('storagePack', 20)->nullable()->after('credits');
                $table->unsignedInteger('storageMb')->nullable()->after('storagePack');
            });
        }

        if (! Schema::hasTable('meetly_settings')) {
            return;
        }
        DB::table('meetly_settings')->whereIn('settingKey', ['credits', 'hourPack'])->delete();

        $saved = json_decode((string) DB::table('meetly_settings')->where('settingKey', 'plans')->value('settingValue'), true);
        if (is_array($saved)) {
            foreach (self::NEW_NUMBERS as $plan => $numbers) {
                if (is_array($saved[$plan] ?? null)) {
                    $saved[$plan] = array_diff_key(array_replace($saved[$plan], $numbers), ['largeRoomMinutes' => 1]);
                }
            }
            DB::table('meetly_settings')->where('settingKey', 'plans')
                ->update(['settingValue' => json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('meetly_payments') && Schema::hasColumn('meetly_payments', 'storagePack')) {
            Schema::table('meetly_payments', function (Blueprint $table) {
                $table->dropColumn(['storagePack', 'storageMb']);
            });
        }
    }
};
