<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Veterinary Dentistry > AI Event Creator (2027-01-02, prepared: the owner gives the details later).
 * An event is its date and what it is; the AI writes its texts (the page, the emails, the Zoom
 * meeting's topic and agenda, the replay email) and each of its four steps (the event page, the
 * Zoom meeting, the Keap flow, the numbers and the replay) keeps its own state in `steps`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vd_events')) {
            return;
        }
        Schema::create('vd_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('title', 191);
            $table->string('kind', 20)->default('webinar');           // EventPlanner::KINDS
            $table->text('about')->nullable();                          // what the event is, in the admin's words
            $table->dateTime('startsAt');                               // Manila time, like every DS AXIS time
            $table->unsignedSmallInteger('durationMinutes')->default(60);
            $table->string('timezone', 40)->default('America/New_York'); // the time zone its time is announced in
            $table->string('status', 16)->default('planned');          // planned | done | canceled
            $table->json('steps')->nullable();                          // page / zoom / keap / report: {state, note, at}
            $table->json('drafts')->nullable();                         // the AI's texts
            $table->dateTime('draftedAt')->nullable();
            $table->text('draftError')->nullable();
            $table->string('pageUrl', 500)->nullable();
            $table->string('zoomUrl', 500)->nullable();
            $table->string('keapCampaignId', 40)->nullable();
            $table->string('replayUrl', 500)->nullable();
            $table->dateTime('replayAt')->nullable();
            $table->unsignedBigInteger('createdBy')->nullable();
            $table->unsignedBigInteger('updatedBy')->nullable();
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();

            $table->index(['delete_status', 'startsAt']);
            $table->index(['status', 'startsAt']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vd_events');
    }
};
