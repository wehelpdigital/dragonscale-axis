<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings > Payments (2026-12-29): how buyers pay, for every business that sells on
 * the web, out of LemonJuice > Settings (the user: "we want to pull that out, then
 * create a new global settings module").
 *
 *   pay_accounts   the accounts buyers send money to: several GCash accounts and
 *                  several bank accounts, each with its QR code (a picture on the
 *                  public disk), a note for the buyer, on/off and its place in the
 *                  list (the first ready one of each kind is the main one)
 *   pay_settings   the rest, one row per key ("main"): the AI receipt check (on,
 *                  approve by itself, review hours, more for the AI to know), PayPal
 *                  on/off and its Sandbox test, and which other businesses' checkouts
 *                  get the main accounts copied to them (anee.io, TouristGuide.ph)
 *   meetly_payments.payAccountId / payAccount   the account a LemonJuice buyer paid
 *                  into, and what it said then (a copy: an account edited or
 *                  removed later does not change what the payment was judged on)
 *
 * LemonJuice's own GCash account and payment switches (meetly_settings "pay") are
 * copied here once: its GCash account becomes the first GCash account, its AI check
 * and PayPal switches the settings. Its support email stays in LemonJuice.
 * Never secrets: PayPal's client ID and secret stay in the environment.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pay_accounts')) {
            Schema::create('pay_accounts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('method', 10);                        // gcash | bank
                $table->string('label', 80)->nullable();             // how the admin tells two accounts apart
                $table->string('bankName', 80)->nullable();          // bank only: BDO, BPI, UnionBank...
                $table->string('accountName', 80);
                $table->string('accountNumber', 40);
                $table->string('nameOnReceipt', 80)->nullable();     // as receipts print it (masked); blank: the account name
                $table->string('branch', 80)->nullable();
                $table->string('qrPath', 255)->nullable();           // a picture on the public disk
                $table->string('note', 500)->nullable();             // for the buyer
                $table->boolean('isEnabled')->default(true);
                $table->unsignedInteger('sortOrder')->default(0);
                $table->unsignedBigInteger('updatedBy')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->index(['method', 'delete_status', 'sortOrder']);
            });
        }

        if (! Schema::hasTable('pay_settings')) {
            Schema::create('pay_settings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('settingKey', 60)->unique();
                $table->longText('settingValue')->nullable();
                $table->unsignedBigInteger('updatedBy')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('meetly_payments')) {
            Schema::table('meetly_payments', function (Blueprint $table) {
                if (! Schema::hasColumn('meetly_payments', 'payAccountId')) {
                    $table->unsignedBigInteger('payAccountId')->nullable()->after('method');
                }
                if (! Schema::hasColumn('meetly_payments', 'payAccount')) {
                    $table->text('payAccount')->nullable()->after('payAccountId');
                }
            });
        }

        $this->copyLemonJuice();
    }

    /** LemonJuice's GCash account and switches, once (never over what Settings > Payments already has). */
    private function copyLemonJuice(): void
    {
        if (! Schema::hasTable('meetly_settings') || DB::table('pay_settings')->where('settingKey', 'main')->exists()) {
            return;
        }
        $pay = json_decode((string) DB::table('meetly_settings')->where('settingKey', 'pay')->value('settingValue'), true);
        if (! is_array($pay)) {
            return;
        }
        $now = now()->format('Y-m-d H:i:s');
        $bool = fn ($v, bool $default) => $v === null ? $default : filter_var($v, FILTER_VALIDATE_BOOLEAN);

        DB::table('pay_settings')->insert([
            'settingKey' => 'main',
            'settingValue' => json_encode([
                'aiCheck' => $bool($pay['aiCheck'] ?? null, true),
                'aiAutoApprove' => $bool($pay['aiAutoApprove'] ?? null, true),
                'reviewHours' => max(1, min(168, (int) ($pay['reviewHours'] ?? 24))),
                'receiptGuide' => trim((string) ($pay['receiptGuide'] ?? '')),
                'paypalEnabled' => $bool($pay['paypalEnabled'] ?? null, false),
                'paypalSandbox' => $bool($pay['paypalSandbox'] ?? null, false),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $number = (string) preg_replace('/\D/', '', (string) ($pay['gcashNumber'] ?? ''));
        $name = trim((string) ($pay['gcashName'] ?? ''));
        if ($number !== '' && $name !== '' && ! DB::table('pay_accounts')->where('method', 'gcash')->exists()) {
            DB::table('pay_accounts')->insert([
                'method' => 'gcash',
                'label' => 'GCash (from LemonJuice)',
                'accountName' => mb_substr($name, 0, 80),
                'accountNumber' => mb_substr($number, 0, 40),
                'nameOnReceipt' => trim((string) ($pay['gcashNameOnReceipt'] ?? '')) ?: null,
                'qrPath' => trim((string) ($pay['gcashQr'] ?? '')) ?: null,
                'note' => trim((string) ($pay['gcashNote'] ?? '')) ?: null,
                'isEnabled' => $bool($pay['gcashEnabled'] ?? null, true),
                'sortOrder' => 1,
                'delete_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('meetly_payments')) {
            Schema::table('meetly_payments', function (Blueprint $table) {
                foreach (['payAccountId', 'payAccount'] as $column) {
                    if (Schema::hasColumn('meetly_payments', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
        Schema::dropIfExists('pay_settings');
        Schema::dropIfExists('pay_accounts');
    }
};
