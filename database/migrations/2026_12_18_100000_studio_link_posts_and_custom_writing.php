<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-18, the user: "have a feature to be able to share a link or a youtube video ...
 * when i just share a link or schedule to post it, it does not auto create the preview";
 * "a button to tag it as custom. custom posts are ... saved for learning in the library of
 * the AI writer so that it slowly learns and follows how i personally create my posts".
 *
 * - studio_posts.link: a link post's address and its preview (App\Services\Studio\StudioLinkPreview:
 *   {url, title, description, image, site, kind: page|youtube, videoId}); a link post has no files.
 *   Each platform shows the preview its own way (Facebook's link card, LinkedIn's article,
 *   a Pinterest pin of the preview picture, a Reddit link post).
 * - studio_posts.custom / studio_library_posts.custom: the admin wrote it (the "Custom" button);
 *   its captions go into studio_voice_samples.
 * - studio_voice_samples: the AI writer's library of the admin's own posts. The caption writers
 *   (StudioText::caption, StudioPostMaker::captions) read a few as examples, and the style notes
 *   learned from them (App\Services\Studio\StudioVoice).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_posts', function (Blueprint $table) {
            if (! Schema::hasColumn('studio_posts', 'link')) {
                $table->json('link')->nullable()->after('caption');
            }
            if (! Schema::hasColumn('studio_posts', 'custom')) {
                $table->boolean('custom')->default(false)->after('priority');
            }
        });
        if (Schema::hasTable('studio_library_posts')) {
            Schema::table('studio_library_posts', function (Blueprint $table) {
                if (! Schema::hasColumn('studio_library_posts', 'custom')) {
                    $table->boolean('custom')->default(false)->after('format');
                }
            });
        }
        if (! Schema::hasTable('studio_voice_samples')) {
            Schema::create('studio_voice_samples', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('brandId')->nullable();
                $table->string('platform', 30)->nullable();
                $table->mediumText('text');
                $table->char('textHash', 40)->nullable(); // sha1 of the words, so the same words are kept once
                $table->string('source', 20)->default('manual'); // post | library | manual
                $table->unsignedBigInteger('sourceId')->nullable();
                $table->unsignedInteger('words')->default(0);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'delete_status']);
                $table->index(['source', 'sourceId']);
                $table->index(['usersId', 'textHash']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_voice_samples');
        if (Schema::hasTable('studio_library_posts') && Schema::hasColumn('studio_library_posts', 'custom')) {
            Schema::table('studio_library_posts', fn (Blueprint $table) => $table->dropColumn('custom'));
        }
        Schema::table('studio_posts', function (Blueprint $table) {
            foreach (['custom', 'link'] as $c) {
                if (Schema::hasColumn('studio_posts', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
