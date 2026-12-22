<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meetly module (2026-12-22): the e-mails before a client's plan ends, and on the day it ended
 * (App\Services\Meetly\MeetlyPlanReminders, set in Meetly > Settings, sent through Resend).
 *
 *   meetly_plan_reminders  one row per e-mail per plan period: kind "before:7", "before:1" or "ended", for the
 *                          planEndsAt it was about (a renewal moves planEndsAt, so the next period gets its own),
 *                          and how sending went (sending | sent | failed)
 *
 * Only creates the table, behind hasTable, so it is safe on any host.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('meetly_plan_reminders')) {
            return;
        }

        Schema::create('meetly_plan_reminders', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('clientId')->index();
            $table->string('ref', 64);
            $table->string('kind', 20);
            $table->dateTime('planEndsAt');
            $table->string('plan', 20);
            $table->string('toEmail', 191);
            $table->string('status', 12)->default('sending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('providerId', 120)->nullable();
            $table->string('lastError', 2000)->nullable();
            $table->dateTime('sentAt')->nullable();
            $table->timestamps();
            $table->unique(['clientId', 'kind', 'planEndsAt'], 'meetly_plan_reminders_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meetly_plan_reminders');
    }
};
