<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meet module (2026-12-02): video meetings by link (guests need no login),
 * recorded in the host's browser as a podcast episode, then transcribed and
 * cut into reels by AI (the clips open in the Studio editor).
 *
 *   meet_rooms         a meeting room: its join code (the link), title, look
 *                      (Studio brand/theme), settings and the live stage
 *                      ("scene": layout, effects, music, lower thirds...)
 *   meet_participants  one person's visit: name, role, status, secret hash
 *   meet_signals       WebRTC offers/answers/ICE and events between browsers
 *                      (short-lived; pruned by meet:run)
 *   meet_messages      the meeting chat
 *   meet_captions      live captions each browser makes of its own speaker
 *   meet_recordings    a recording (the video and its audio are studio_media)
 *                      with its speaker timeline, transcript and AI notes
 *   meet_clips         moments worth a reel (AI or by hand)
 *
 * Only creates tables, each behind hasTable, so it is safe on any host.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meet_rooms')) {
            Schema::create('meet_rooms', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->string('code', 16)->unique();
                $table->string('title', 150);
                $table->text('description')->nullable();
                $table->string('mode', 20)->default('meeting'); // meeting | talk
                $table->unsignedBigInteger('brandId')->nullable();
                $table->unsignedBigInteger('themeId')->nullable();
                $table->json('settings')->nullable();
                $table->longText('scene')->nullable();
                $table->unsignedInteger('sceneVersion')->default(0);
                $table->unsignedBigInteger('epochMs')->default(0);
                $table->string('status', 20)->default('idle'); // idle | live | ended
                $table->dateTime('lockedAt')->nullable();
                $table->dateTime('scheduledAt')->nullable();
                $table->string('seriesToken', 40)->nullable()->unique();
                $table->dateTime('lastActiveAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'delete_status']);
            });
        }

        if (! Schema::hasTable('meet_participants')) {
            Schema::create('meet_participants', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('roomId');
                $table->string('peerId', 36)->unique();
                $table->string('secretHash', 64);
                $table->unsignedBigInteger('usersId')->nullable();
                $table->string('name', 80);
                $table->string('headline', 120)->nullable();
                $table->string('role', 10)->default('guest'); // host | cohost | guest
                $table->string('status', 10)->default('waiting'); // waiting | in | left | denied | removed
                $table->json('meta')->nullable();
                $table->string('ip', 45)->nullable();
                $table->string('userAgent', 255)->nullable();
                $table->dateTime('joinedAt')->nullable();
                $table->dateTime('lastSeenAt')->nullable();
                $table->dateTime('leftAt')->nullable();
                $table->timestamps();
                $table->index(['roomId', 'status', 'lastSeenAt']);
            });
        }

        if (! Schema::hasTable('meet_signals')) {
            Schema::create('meet_signals', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('roomId');
                $table->string('fromPeer', 36);
                $table->string('toPeer', 36)->nullable();
                $table->string('kind', 20);
                $table->longText('payload')->nullable();
                $table->dateTime('createdAt', 3)->nullable();
                $table->index(['roomId', 'id']);
                $table->index(['roomId', 'toPeer', 'id']);
                $table->index('createdAt');
            });
        }

        if (! Schema::hasTable('meet_messages')) {
            Schema::create('meet_messages', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('roomId');
                $table->unsignedBigInteger('participantId')->nullable();
                $table->string('peerId', 36)->nullable();
                $table->string('name', 80);
                $table->text('body');
                $table->string('kind', 10)->default('chat'); // chat | system
                $table->string('uid', 40)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['roomId', 'id']);
            });
        }

        if (! Schema::hasTable('meet_captions')) {
            Schema::create('meet_captions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('roomId');
                $table->unsignedBigInteger('participantId')->nullable();
                $table->string('peerId', 36)->nullable();
                $table->string('name', 80);
                $table->text('text');
                $table->unsignedBigInteger('startMs');
                $table->unsignedBigInteger('endMs');
                $table->string('lang', 12)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['roomId', 'startMs']);
            });
        }

        if (! Schema::hasTable('meet_recordings')) {
            Schema::create('meet_recordings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('roomId');
                $table->unsignedBigInteger('usersId');
                $table->string('title', 150);
                $table->string('status', 20)->default('recording'); // recording | saving | uploading | ready | failed
                $table->unsignedBigInteger('startedAtMs')->default(0);
                $table->unsignedBigInteger('durationMs')->default(0);
                $table->unsignedInteger('width')->nullable();
                $table->unsignedInteger('height')->nullable();
                $table->unsignedBigInteger('mediaId')->nullable();
                $table->unsignedBigInteger('audioMediaId')->nullable();
                $table->longText('speakers')->nullable();
                $table->longText('layout')->nullable();
                $table->string('transcriptStatus', 20)->default('none'); // none | queued | running | done | failed
                $table->string('transcriptSource', 20)->nullable(); // openai | gemini | captions
                $table->longText('transcript')->nullable();
                $table->text('transcriptError')->nullable();
                $table->string('aiStatus', 20)->default('none'); // none | queued | running | done | failed
                $table->text('aiError')->nullable();
                $table->longText('notes')->nullable();
                $table->boolean('isPublic')->default(false);
                $table->string('publicToken', 40)->nullable()->unique();
                $table->text('error')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'delete_status']);
                $table->index(['roomId', 'status']);
                $table->index('transcriptStatus');
                $table->index('aiStatus');
            });
        }

        if (! Schema::hasTable('meet_clips')) {
            Schema::create('meet_clips', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('recordingId');
                $table->unsignedBigInteger('usersId');
                $table->decimal('startSec', 10, 2);
                $table->decimal('endSec', 10, 2);
                $table->string('title', 150)->nullable();
                $table->string('hook', 200)->nullable();
                $table->text('caption')->nullable();
                $table->string('hashtags', 255)->nullable();
                $table->unsignedTinyInteger('score')->nullable();
                $table->text('reason')->nullable();
                $table->string('source', 10)->default('ai'); // ai | manual
                $table->string('status', 20)->default('idea'); // idea | made
                $table->unsignedBigInteger('mediaId')->nullable();
                $table->unsignedBigInteger('projectId')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['recordingId', 'delete_status']);
            });
        }
    }

    public function down(): void
    {
        foreach (['meet_clips', 'meet_recordings', 'meet_captions', 'meet_messages', 'meet_signals', 'meet_participants', 'meet_rooms'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
