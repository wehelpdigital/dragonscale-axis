<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-23: who is behind a group share's numbers (StudioShareEngagements).
 * The user: "in the group campaign, it says 2 interactions, results are not shown in a
 * report graph manner, and details are not shown like it says 2 comments but no way to
 * see those comments (of course we need to see those as well) and so on".
 *
 *  studio_share_engagements  what the Sharer extension (1.11.0) reads under a group or
 *                            profile share besides its numbers: each comment (who, what
 *                            they wrote, when Facebook said, its own link), and the people
 *                            in Facebook's "who reacted" and "who shared" lists. One row per
 *                            comment or person per share; a later read updates it (lastSeenAt).
 *
 * hasTable guarded, so it is safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('studio_share_engagements')) {
            return;
        }
        Schema::create('studio_share_engagements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usersId');
            $table->string('shareType', 8);                       // group (studio_group_shares) | profile (studio_profile_shares)
            $table->unsignedBigInteger('shareId');
            $table->string('kind', 8);                            // comment | reaction | share
            $table->string('itemKey', 64);                        // c<comment id>, p<person>, or h<sha1> when Facebook gave neither
            $table->string('personKey', 80)->nullable();          // the person's Facebook id or username
            $table->string('name', 190);
            $table->string('profileUrl', 500)->nullable();
            $table->string('reaction', 10)->nullable();           // like | love | care | haha | wow | sad | angry (when Facebook said)
            $table->text('text')->nullable();                     // a comment's words
            $table->boolean('isReply')->default(false);           // a reply to another comment
            $table->boolean('hasMedia')->default(false);          // a comment with a photo, sticker or GIF
            $table->unsignedInteger('likes')->nullable();         // a comment's own reactions
            $table->string('whenText', 40)->nullable();           // when, as Facebook showed it ("2d", "3 hours ago")
            $table->string('url', 500)->nullable();               // the comment's own link
            $table->dateTime('firstSeenAt');
            $table->dateTime('lastSeenAt');
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();
            $table->unique(['shareType', 'shareId', 'kind', 'itemKey'], 'studio_share_eng_item');
            $table->index(['usersId', 'shareType', 'shareId'], 'studio_share_eng_share');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_share_engagements');
    }
};
