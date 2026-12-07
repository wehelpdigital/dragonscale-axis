<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meetly module (2026-12-07): the tables of the Meetly module in DS AXIS.
 * Meetly (the video-meeting SaaS) never reads this database; it calls
 * /api/meetly/v1 and this app writes these tables (and /ecom-orders) for it.
 *
 *   meetly_clients          one row per Meetly user, as Meetly last described it
 *                           (POST /clients), plus what is decided here: suspension, notes
 *   meetly_payments         every checkout (plan or hour packs): the amount AXIS
 *                           computed, GCash receipt + AI reading, or the PayPal order,
 *                           the review, and how the event to Meetly went
 *   meetly_settings         the module's settings shelf (plans, hour pack, payments; never secrets)
 *   meetly_events           every signed event sent to Meetly, with its delivery attempts
 *   meetly_support_tickets  the support form's tickets (MTL-000123)
 *   meetly_api_requests     the request log either way (path and status only, no bodies)
 *
 * Only creates tables, each behind hasTable, so it is safe on any host and
 * touches nothing that already exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meetly_clients')) {
            Schema::create('meetly_clients', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('ref', 64)->unique();
                $table->string('name', 150)->nullable();
                $table->string('email', 191)->nullable()->index();
                $table->string('phone', 30)->nullable();
                $table->string('plan', 20)->default('free')->index();
                $table->dateTime('planEndsAt')->nullable();
                // active | suspended (decided here, sent to Meetly as client.status)
                $table->string('status', 12)->default('active');
                $table->string('statusReason', 500)->nullable();
                $table->dateTime('registeredAt')->nullable();
                $table->dateTime('lastSeenAt')->nullable();
                // {meetings, meetingMinutes, largeRoomMinutes, recordings, storageBytes}
                $table->json('stats')->nullable();
                // Admin notes (internal, never sent to Meetly).
                $table->text('notes')->nullable();
                $table->dateTime('syncedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('meetly_payments')) {
            Schema::create('meetly_payments', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('token', 40)->unique();
                $table->unsignedBigInteger('clientId')->nullable()->index();
                $table->string('ref', 64)->index();
                $table->string('name', 150)->nullable();
                $table->string('email', 191)->nullable();
                // plan | hours
                $table->string('itemType', 10);
                $table->string('plan', 20)->nullable();
                $table->unsignedTinyInteger('months')->nullable();
                $table->unsignedTinyInteger('packs')->nullable();
                $table->unsignedInteger('hours')->nullable();
                $table->unsignedInteger('validDays')->nullable();
                $table->string('title', 160);
                $table->decimal('amount', 15, 2);
                $table->string('currency', 3)->default('PHP');
                // pending | review | paid | rejected | cancelled | expired
                $table->string('status', 12)->default('pending')->index();
                // gcash | paypal
                $table->string('method', 10)->nullable();
                $table->string('reference', 64)->nullable()->index();
                // The reference as one comparable key (letters and digits, capitals): duplicate checks.
                $table->string('referenceKey', 64)->nullable()->index();
                $table->string('senderNumber', 20)->nullable();
                $table->string('senderName', 100)->nullable();
                $table->string('proofPath', 255)->nullable();
                $table->string('proofMime', 40)->nullable();
                $table->string('proofSha', 64)->nullable()->index();
                // The AI's reading and the code's judgement of the receipt.
                $table->json('aiVerdict')->nullable();
                // running | pass | fail | unsure | error | skipped
                $table->string('aiStatus', 12)->nullable();
                // Shown to the buyer (a rejection reason, say).
                $table->string('note', 1000)->nullable();
                // Internal only.
                $table->text('adminNote')->nullable();
                $table->string('paypalOrderId', 40)->nullable()->index();
                $table->string('paypalCaptureId', 40)->nullable();
                $table->string('paypalPayer', 255)->nullable();
                $table->dateTime('paypalCheckedAt')->nullable();
                $table->string('ip', 45)->nullable();
                $table->dateTime('paidAt')->nullable();
                $table->dateTime('reviewedAt')->nullable();
                $table->unsignedBigInteger('reviewedBy')->nullable();
                $table->dateTime('expiresAt')->nullable();
                // The last payment.updated event: delivered | pending | failed
                $table->string('callbackStatus', 12)->nullable();
                $table->unsignedSmallInteger('callbackAttempts')->default(0);
                $table->string('callbackLastError', 1000)->nullable();
                $table->dateTime('callbackNextAt')->nullable();
                // The /ecom-orders order a paid payment was logged as.
                $table->unsignedBigInteger('ecomOrderId')->nullable();
                $table->string('ecomError', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('meetly_settings')) {
            Schema::create('meetly_settings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('settingKey', 60)->unique();
                $table->longText('settingValue')->nullable();
                $table->unsignedBigInteger('updatedBy')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('meetly_events')) {
            Schema::create('meetly_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('eventId', 48)->unique();
                // payment.updated | client.plan | client.status | client.hours
                $table->string('type', 30)->index();
                $table->unsignedBigInteger('paymentId')->nullable()->index();
                $table->string('clientRef', 64)->nullable()->index();
                // The exact body sent, so every retry sends the same event.
                $table->longText('body');
                // pending | delivered | failed
                $table->string('status', 12)->default('pending')->index();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->unsignedSmallInteger('lastHttpStatus')->nullable();
                $table->string('lastError', 1000)->nullable();
                $table->dateTime('lastAttemptAt')->nullable();
                $table->dateTime('nextAttemptAt')->nullable()->index();
                $table->dateTime('deliveredAt')->nullable();
                // [{at, status, error, ms}] newest last, at most 10.
                $table->json('attemptLog')->nullable();
                $table->unsignedBigInteger('createdBy')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('meetly_support_tickets')) {
            Schema::create('meetly_support_tickets', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('number', 20)->nullable()->unique();
                $table->string('ref', 64)->nullable()->index();
                $table->unsignedBigInteger('clientId')->nullable()->index();
                $table->string('name', 150);
                $table->string('email', 191);
                $table->string('subject', 200);
                $table->text('message');
                // billing | technical | account | sales | other
                $table->string('category', 20)->default('other');
                // open | answered | closed
                $table->string('status', 12)->default('open')->index();
                $table->text('internalNotes')->nullable();
                $table->dateTime('answeredAt')->nullable();
                $table->dateTime('closedAt')->nullable();
                $table->unsignedBigInteger('handledBy')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('meetly_api_requests')) {
            Schema::create('meetly_api_requests', function (Blueprint $table) {
                $table->bigIncrements('id');
                // in (Meetly called us) | out (we called Meetly)
                $table->string('direction', 3);
                $table->string('method', 6);
                $table->string('path', 191);
                $table->unsignedSmallInteger('status')->nullable();
                $table->string('errorCode', 40)->nullable();
                $table->unsignedInteger('durationMs')->nullable();
                $table->string('requestId', 36)->nullable();
                $table->string('ip', 45)->nullable();
                $table->string('note', 255)->nullable();
                $table->dateTime('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        foreach (['meetly_api_requests', 'meetly_support_tickets', 'meetly_events', 'meetly_settings', 'meetly_payments', 'meetly_clients'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
