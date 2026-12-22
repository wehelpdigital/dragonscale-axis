<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-23): John Tugare's Facebook Marketplace, run through
 * the "DS AXIS Facebook Sharer" extension (1.12.0) in his signed-in Chrome:
 *
 *   fbm_listings   things to sell: made here (photos, title, price, category, condition, words,
 *                  where), listed on Marketplace by the extension, then followed (listed, sold)
 *   fbm_threads    the Marketplace chats with buyers, as the extension reads them, each with its
 *                  place in a reply flow (step, when it moves on, what happened)
 *   fbm_messages   the messages of a chat: theirs (read) and ours (written by a flow or the
 *                  admin, sent by the extension)
 *   fbm_flows      the reply flows (the shared flow builder): what to answer, when the AI decides,
 *                  follow-ups, when to hand the chat to the admin
 *   fbm_settings   one row per admin: on/off, hours, pace, what the AI knows about the seller
 *   fbm_log        what happened, newest first
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbm_listings')) {
            Schema::create('fbm_listings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('title', 150);
                $table->decimal('price', 15, 2)->default(0);
                $table->string('category', 80)->nullable();
                $table->string('condition', 30)->nullable();
                $table->text('description')->nullable();
                $table->string('location', 120)->nullable();
                // [{path, mime, name, sizeBytes}] in Studio's storage (folder marketplace)
                $table->json('photos')->nullable();
                // what the reply flows' AI may tell buyers beyond the words: lowest price, meet-ups, stock...
                $table->text('aiNotes')->nullable();
                // the reply flow for chats about this listing (null: the default flow)
                $table->unsignedBigInteger('flowId')->nullable();
                // draft | queued (for the extension) | posting | listed | needs_you | failed | sold | removed
                $table->string('status', 20)->default('draft');
                $table->string('listingUrl', 500)->nullable();
                $table->string('fbListingId', 40)->nullable();
                $table->dateTime('queuedAt')->nullable();
                $table->dateTime('stepAt')->nullable();
                $table->dateTime('listedAt')->nullable();
                $table->dateTime('soldAt')->nullable();
                $table->unsignedTinyInteger('tries')->default(0);
                $table->string('lastError', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'delete_status', 'status']);
                $table->index(['usersId', 'fbListingId']);
            });
        }

        if (! Schema::hasTable('fbm_flows')) {
            Schema::create('fbm_flows', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('name', 160);
                $table->longText('graph')->nullable();
                $table->boolean('isOn')->default(false);
                // the flow for chats whose listing has no flow of its own (one per admin)
                $table->boolean('isDefault')->default(false);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'delete_status', 'isOn']);
            });
        }

        if (! Schema::hasTable('fbm_threads')) {
            Schema::create('fbm_threads', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                // Facebook's id of the chat (from its address), unique per admin
                $table->string('threadKey', 60);
                $table->string('threadUrl', 500)->nullable();
                $table->string('buyerName', 160)->nullable();
                // selling (a buyer asks about one of ours) | buying
                $table->string('role', 10)->default('selling');
                $table->unsignedBigInteger('listingId')->nullable();
                $table->string('listingTitle', 200)->nullable();
                // the chat list's last line and time, to see what changed without opening it
                $table->string('snippet', 300)->nullable();
                $table->dateTime('lastMessageAt')->nullable();
                $table->boolean('unread')->default(false);
                // the chat must be opened and read (something new in the list)
                $table->boolean('needsRead')->default(false);
                $table->dateTime('readAt')->nullable();
                $table->dateTime('stepAt')->nullable();
                $table->unsignedTinyInteger('readTries')->default(0);
                // open | needs_you (handed over) | closed | ignored
                $table->string('status', 20)->default('open');
                $table->string('handoffReason', 300)->nullable();
                $table->string('label', 60)->nullable();
                // the reply flow: where the chat is in it
                $table->unsignedBigInteger('flowId')->nullable();
                // active | waiting (for the buyer) | done | stopped | null (not in a flow)
                $table->string('runStatus', 20)->nullable();
                $table->string('stepId', 40)->nullable();
                $table->dateTime('stepSince')->nullable();
                $table->dateTime('nextAt')->nullable();
                $table->unsignedTinyInteger('tries')->default(0);
                $table->string('outcome', 200)->nullable();
                $table->json('context')->nullable();
                $table->json('trail')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['usersId', 'threadKey']);
                $table->index(['usersId', 'status']);
                $table->index(['runStatus', 'nextAt']);
            });
        }

        if (! Schema::hasTable('fbm_messages')) {
            Schema::create('fbm_messages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('threadId');
                // in (the buyer) | out (us)
                $table->string('direction', 3);
                $table->text('body');
                // what it is, to never keep the same message twice (direction + words + its place)
                $table->char('fingerprint', 40);
                // out: queued | sending | sent | failed | unsure | cancelled; in: read
                $table->string('status', 12)->default('read');
                // who wrote ours: flow | admin | facebook (sent outside DS AXIS, seen in the chat)
                $table->string('author', 10)->nullable();
                $table->string('stepId', 40)->nullable();
                $table->dateTime('dueAt')->nullable();
                $table->dateTime('stepAt')->nullable();
                $table->dateTime('sentAt')->nullable();
                $table->unsignedTinyInteger('tries')->default(0);
                $table->string('error', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['threadId', 'id']);
                $table->index(['usersId', 'status', 'dueAt']);
                $table->index(['threadId', 'fingerprint']);
            });
        }

        if (! Schema::hasTable('fbm_settings')) {
            Schema::create('fbm_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId')->unique();
                $table->json('values')->nullable();
                $table->dateTime('inboxReadAt')->nullable();
                $table->dateTime('pausedUntil')->nullable();
                $table->string('pauseReason', 500)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('fbm_log')) {
            Schema::create('fbm_log', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('kind', 20);
                $table->string('message', 500);
                $table->unsignedBigInteger('threadId')->nullable();
                $table->unsignedBigInteger('listingId')->nullable();
                $table->timestamps();
                $table->index(['usersId', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fbm_log');
        Schema::dropIfExists('fbm_settings');
        Schema::dropIfExists('fbm_messages');
        Schema::dropIfExists('fbm_threads');
        Schema::dropIfExists('fbm_flows');
        Schema::dropIfExists('fbm_listings');
    }
};
