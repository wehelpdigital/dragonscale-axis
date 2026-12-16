<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-16: the swipe file (StudioSwipes). The user: "an extension
 * ... that will allow me to have additional button on posts in the different
 * social media i am looking at that when clicked saves it as a bookmark in the
 * system and have the option to categorize it ... like a swipe file".
 *
 *  studio_swipe_categories  the admin's own folders (Hooks, Carousels, ...), a colour each
 *  studio_swipes            one saved post: where it came from (platform, address,
 *                           author), its words, a picture of how it looked (the
 *                           extension's screenshot of the post), the admin's note
 *                           and category
 *  studio_swipe_settings    the "DS AXIS Swipe File" extension's key (sha256 only),
 *                           when it was last seen and its version, one row per admin
 *
 * hasTable guarded, so it is safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_swipe_categories')) {
            Schema::create('studio_swipe_categories', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('name', 60);
                $table->string('color', 7)->nullable();                  // #RRGGBB
                $table->unsignedInteger('sortOrder')->default(0);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'delete_status']);
            });
        }

        if (! Schema::hasTable('studio_swipes')) {
            Schema::create('studio_swipes', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('categoryId')->nullable();     // null: no category
                $table->string('platform', 20)->default('web');          // facebook | instagram | linkedin | x | tiktok | youtube | reddit | pinterest | threads | web
                $table->string('url', 1000)->nullable();                 // the post's own address (null: it could not be read)
                $table->char('urlKey', 64)->nullable();                  // sha256 of the cleaned address (or of the words): one save per post
                $table->string('pageUrl', 1000)->nullable();             // the page it was saved from
                $table->string('authorName', 190)->nullable();
                $table->string('authorUrl', 1000)->nullable();
                $table->string('title', 300)->nullable();                // a video's or a Reddit post's title
                $table->mediumText('text')->nullable();                  // the post's words
                $table->text('note')->nullable();                        // the admin's own note (why it is worth keeping)
                $table->string('mediaType', 20)->nullable();             // text | image | photos | video | link
                $table->string('mediaUrl', 1500)->nullable();            // its first picture or thumbnail, as the platform served it
                $table->string('shotPath', 300)->nullable();             // the screenshot of the post (storage)
                $table->unsignedSmallInteger('shotWidth')->nullable();
                $table->unsignedSmallInteger('shotHeight')->nullable();
                $table->dateTime('postedAt')->nullable();
                $table->json('stats')->nullable();                       // likes, comments, shares, views as the page showed them
                $table->string('savedFrom', 12)->default('button');      // button | menu | popup | shortcut | page
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'delete_status', 'created_at']);
                $table->index(['usersId', 'categoryId']);
                $table->index(['usersId', 'urlKey']);
            });
        }

        if (! Schema::hasTable('studio_swipe_settings')) {
            Schema::create('studio_swipe_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId')->unique();
                $table->char('agentTokenHash', 64)->nullable()->unique(); // sha256 of the sws_... key
                $table->string('agentTokenHint', 8)->nullable();         // its last 4 letters, for the screen
                $table->dateTime('agentSeenAt')->nullable();
                $table->string('agentVersion', 20)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_swipe_settings');
        Schema::dropIfExists('studio_swipes');
        Schema::dropIfExists('studio_swipe_categories');
    }
};
