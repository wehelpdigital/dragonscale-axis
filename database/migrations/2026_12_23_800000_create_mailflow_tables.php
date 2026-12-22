<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email flows (2026-12-23): the email flow builder for TouristGuide.ph (business inquiries,
 * travelers and business owners who sign up on the site) and Salpakan Generals (new players,
 * players who stopped playing, buyers, newsletters). One engine for both
 * (App\Services\MailFlows), told apart by `audience`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mailflow_flows')) {
            Schema::create('mailflow_flows', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId')->nullable();
                $table->string('audience', 20);
                $table->string('name', 160);
                // the Start step's trigger, copied here to find the flows an event starts
                $table->string('trigger', 40)->default('');
                $table->longText('graph')->nullable();
                $table->boolean('isOn')->default(false);
                // when it was first switched on: people from before then only go in when the Start step says so
                $table->dateTime('startedAt')->nullable();
                $table->dateTime('lastEnrollAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['audience', 'delete_status', 'isOn']);
            });
        }

        if (! Schema::hasTable('mailflow_contacts')) {
            Schema::create('mailflow_contacts', function (Blueprint $table) {
                $table->id();
                $table->string('audience', 20);
                $table->string('email', 191);
                $table->string('name', 160)->nullable();
                // where they came from: rg_inquiry, rg_account, game_player, ... and its id there
                $table->string('sourceType', 30)->nullable();
                $table->string('sourceId', 64)->nullable();
                // what the emails may say about them ({business_name}, {username}, ...)
                $table->json('data')->nullable();
                $table->string('label', 60)->nullable();
                $table->dateTime('unsubscribedAt')->nullable();
                $table->dateTime('bouncedAt')->nullable();
                $table->dateTime('lastEmailAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['audience', 'email']);
                $table->index(['audience', 'sourceType', 'sourceId']);
            });
        }

        if (! Schema::hasTable('mailflow_runs')) {
            Schema::create('mailflow_runs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('flowId');
                $table->unsignedBigInteger('contactId');
                $table->string('audience', 20);
                // one run per person per flow and "cycle": 'once', a purchase's id, the day an idle spell began
                $table->string('cycleKey', 60)->default('once');
                $table->string('status', 20)->default('active'); // active | done | stopped | failed
                $table->string('stepId', 40)->nullable();
                $table->dateTime('stepSince')->nullable();
                $table->dateTime('nextAt')->nullable();
                $table->unsignedTinyInteger('tries')->default(0);
                $table->dateTime('enteredAt')->nullable();
                $table->dateTime('endedAt')->nullable();
                $table->string('outcome', 200)->nullable();
                $table->json('context')->nullable();
                $table->json('trail')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['flowId', 'contactId', 'cycleKey']);
                $table->index(['status', 'nextAt']);
                $table->index(['flowId', 'status', 'stepId']);
            });
        }

        if (! Schema::hasTable('mailflow_sends')) {
            Schema::create('mailflow_sends', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('runId')->nullable();
                $table->unsignedBigInteger('flowId')->nullable();
                $table->unsignedBigInteger('contactId')->nullable();
                $table->string('audience', 20);
                $table->string('stepId', 40)->nullable();
                $table->string('toEmail', 191);
                $table->string('subject', 300)->nullable();
                $table->longText('html')->nullable();
                $table->string('status', 20)->default('sent'); // sent | failed | test
                $table->string('error', 500)->nullable();
                $table->string('via', 60)->nullable();
                $table->string('messageId', 191)->nullable();
                // the open pixel, the click links and the unsubscribe link carry it
                $table->char('token', 32)->unique();
                $table->dateTime('sentAt')->nullable();
                $table->dateTime('openedAt')->nullable();
                $table->dateTime('clickedAt')->nullable();
                $table->unsignedInteger('opens')->default(0);
                $table->unsignedInteger('clicks')->default(0);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['flowId', 'stepId', 'status']);
                $table->index(['audience', 'sentAt']);
                $table->index('contactId');
            });
        }

        if (! Schema::hasTable('mailflow_events')) {
            Schema::create('mailflow_events', function (Blueprint $table) {
                $table->id();
                $table->string('audience', 20);
                $table->string('type', 60);
                $table->string('uuid', 64)->nullable()->unique();
                $table->string('email', 191)->nullable();
                $table->json('payload')->nullable();
                $table->dateTime('receivedAt')->nullable();
                $table->dateTime('handledAt')->nullable();
                $table->string('note', 300)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['audience', 'type', 'receivedAt']);
                $table->index(['audience', 'email']);
            });
        }

        if (! Schema::hasTable('mailflow_settings')) {
            Schema::create('mailflow_settings', function (Blueprint $table) {
                $table->id();
                $table->string('audience', 20)->unique();
                $table->json('values')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['mailflow_settings', 'mailflow_events', 'mailflow_sends', 'mailflow_runs', 'mailflow_contacts', 'mailflow_flows'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
