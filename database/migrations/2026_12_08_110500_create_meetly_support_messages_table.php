<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meetly module (2026-12-08): support tickets become threads.
 *
 *   meetly_support_messages  the replies on a ticket after its first message
 *                            (kept on meetly_support_tickets.message): staff
 *                            answers written here or in Meetly's /admin, and the
 *                            customer's answers from Meetly's Help & support page.
 *                            Each staff answer is sent to Meetly as ticket.message
 *                            (eventId), which e-mails the customer.
 *
 * Only creates the table, behind hasTable, so it is safe on any host.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meetly_support_messages')) {
            Schema::create('meetly_support_messages', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('ticketId')->index();
                // customer | staff
                $table->string('author', 10);
                $table->string('authorName', 150)->nullable();
                $table->string('authorEmail', 191)->nullable();
                $table->text('body');
                // axis (written here) | meetly (Meetly's /admin or the customer in Meetly)
                $table->string('via', 10)->default('axis');
                // The DS AXIS user who wrote a staff answer here (null from Meetly).
                $table->unsignedBigInteger('createdBy')->nullable();
                // The ticket.message event that carried a staff answer to Meetly.
                $table->string('eventId', 60)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('meetly_support_messages');
    }
};
