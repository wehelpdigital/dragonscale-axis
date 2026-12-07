<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-07: the Post library.
 *
 *   studio_post_pillars    the content pillars posts are sorted under (shared:
 *                          Educational, Critical opinion, Amazing share, ...)
 *   studio_library_posts   one post "project" of an admin: a company, a pillar,
 *                          the words on the picture, the thinking behind it, the
 *                          sources, and its photo (a free-licence photo fetched
 *                          into the library, with its credit)
 *   studio_library_files   one file of a post per platform (Facebook, Instagram,
 *                          LinkedIn, X): its size, its caption, the design made
 *                          from it once opened in the Post designer, and the last
 *                          image exported and post scheduled from it
 *
 * Ready-made posts (database/data/studio-library/<brandKey>/*.json) are loaded
 * per admin from the page; seedKey keeps a reload from adding them twice.
 * hasTable guarded, so it is safe on any host.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_post_pillars')) {
            Schema::create('studio_post_pillars', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->nullable();     // who added it (null = built in)
                $table->string('pillarKey', 40)->unique();
                $table->string('name', 60);
                $table->string('description', 255)->nullable();
                $table->string('icon', 40)->nullable();                 // boxicons class
                $table->string('color', 9)->nullable();                 // hex
                $table->unsignedInteger('sortOrder')->default(0);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });

            $now = now('Asia/Manila');
            $pillars = [
                ['educational', 'Educational', 'Teach one useful, correct thing.', 'bx-book-open', '#556ee6'],
                ['critical_opinion', 'Critical opinion', 'A clear stand against a common belief, with the reason.', 'bx-message-square-error', '#f46a6a'],
                ['amazing_share', 'Amazing share', 'A real, striking thing worth sharing.', 'bx-star', '#f1b44c'],
                ['quotes', 'Quotes', 'A line worth saving.', 'bxs-quote-alt-left', '#7c3aed'],
                ['tips', 'Tips & how-to', 'Three practical steps.', 'bx-list-check', '#34c38f'],
                ['stories', 'Stories', 'A true story or a clear example, with a lesson.', 'bx-book-reader', '#0d9488'],
                ['questions', 'Questions', 'Start a conversation in the comments.', 'bx-conversation', '#50a5f1'],
                ['myth_fact', 'Myth vs fact', 'Bust a common belief with the facts.', 'bx-shield-x', '#e83e8c'],
            ];
            foreach ($pillars as $i => [$key, $name, $about, $icon, $color]) {
                DB::table('studio_post_pillars')->insert([
                    'pillarKey' => $key, 'name' => $name, 'description' => $about, 'icon' => $icon, 'color' => $color,
                    'sortOrder' => $i, 'delete_status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        if (! Schema::hasTable('studio_library_posts')) {
            Schema::create('studio_library_posts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('brandId');
                $table->unsignedBigInteger('pillarId');
                $table->string('title', 150);
                $table->string('template', 40)->nullable();             // the Post designer template the files start from
                $table->longText('words')->nullable();                  // JSON: label, headline, sub, points[], quote, name, quoteType
                $table->text('thinking')->nullable();                   // who it is for, the insight, why true, why this photo, the aim
                $table->text('sources')->nullable();                    // JSON list of web addresses
                $table->string('alt', 300)->nullable();                 // what the photo shows
                $table->unsignedBigInteger('photoMediaId')->nullable(); // studio_media (source stock) once fetched
                $table->text('photo')->nullable();                      // JSON: where the photo comes from, its licence and credit, status pending|ready|failed
                $table->string('source', 10)->default('manual');        // starter | manual | copy
                $table->string('seedKey', 60)->nullable();              // the ready-made post's key
                $table->unsignedInteger('timesScheduled')->default(0);
                $table->dateTime('lastScheduledAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->index(['usersId', 'brandId', 'pillarId']);
                $table->index(['usersId', 'seedKey']);
            });
        }

        if (! Schema::hasTable('studio_library_files')) {
            Schema::create('studio_library_files', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('postId')->index();          // studio_library_posts
                $table->string('platform', 20);                         // facebook | instagram | linkedin | x
                $table->string('sizeKey', 30);                          // config studio.design_sizes
                $table->text('caption')->nullable();
                $table->unsignedBigInteger('projectId')->nullable();    // the design (studio_projects, kind design) once opened
                $table->unsignedBigInteger('mediaId')->nullable();      // the last image exported from it
                $table->unsignedBigInteger('lastPostId')->nullable();   // the last studio_posts row scheduled from it
                $table->dateTime('lastScheduledAt')->nullable();
                $table->unsignedInteger('sortOrder')->default(0);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->index(['usersId', 'platform']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_library_files');
        Schema::dropIfExists('studio_library_posts');
        Schema::dropIfExists('studio_post_pillars');
    }
};
