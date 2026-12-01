<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio module (2026-11-29): make short videos and photos for the companies'
 * social media, edit them, and schedule them to every platform at once.
 *
 *   studio_settings      key/value: the platforms' developer-app credentials and
 *                        the AI keys (secrets encrypted with APP_KEY)
 *   studio_themes        the looks a trivia/title text can take (anee,
 *                        Dragon Scale Games, Salpakan, John Tugare...)
 *   studio_brands        the companies posts go out for (anee.io, johntugare,
 *                        dragonscalegames), each with a default theme
 *   studio_accounts      a brand's connected social account on one platform
 *                        (tokens encrypted)
 *   studio_media         every file: recordings, uploads, AI results, music,
 *                        voiceovers and exported videos/photos
 *   studio_uploads       a chunked upload in progress (S3 multipart or a local file)
 *   studio_projects      an edit: its size preset and its timeline (JSON)
 *   studio_ai_jobs       an AI image/video being generated
 *   studio_posts         a scheduled post (one media, one caption, one time)
 *   studio_post_targets  where a post goes: one row per account, each with
 *                        its own status, options and result link
 *
 * Shared by every admin: settings, themes, brands and accounts (company
 * infrastructure; usersId records who added them). Per admin (usersId):
 * media, uploads, projects, AI jobs and posts.
 *
 * Only creates tables, each behind hasTable, and seeds the three brands and
 * four themes the first time, so it is safe on any host.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_settings')) {
            Schema::create('studio_settings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('settingKey', 80)->unique();
                $table->longText('settingValue')->nullable();
                $table->boolean('isSecret')->default(false);
                $table->unsignedBigInteger('usersId')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('studio_themes')) {
            Schema::create('studio_themes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->nullable();
                $table->string('themeKey', 40)->unique();
                $table->string('name', 80);
                // primary, accent, text, card, cardText, label, labelText, stroke
                $table->json('colors')->nullable();
                $table->string('headingFont', 60)->default('Poppins');
                $table->string('bodyFont', 60)->default('Poppins');
                $table->string('triviaLabel', 40)->default('DID YOU KNOW?');
                $table->unsignedSmallInteger('radius')->default(28);
                $table->string('logoPath', 255)->nullable();
                // extra look: shadow, uppercase label, emoji, card opacity
                $table->json('style')->nullable();
                $table->unsignedSmallInteger('sortOrder')->default(0);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('studio_brands')) {
            Schema::create('studio_brands', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->nullable();
                $table->string('brandKey', 40)->unique();
                $table->string('name', 80);
                $table->string('website', 255)->nullable();
                $table->unsignedBigInteger('themeId')->nullable();
                $table->string('logoPath', 255)->nullable();
                // Who the brand is, for the AI that suggests trivia and captions.
                $table->text('description')->nullable();
                $table->string('defaultHashtags', 500)->nullable();
                $table->unsignedSmallInteger('sortOrder')->default(0);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('studio_accounts')) {
            Schema::create('studio_accounts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->nullable();
                $table->unsignedBigInteger('brandId');
                // facebook | instagram | youtube | tiktok | linkedin | x
                $table->string('platform', 20);
                $table->string('externalId', 120);
                $table->string('name', 150)->nullable();
                $table->string('username', 150)->nullable();
                $table->text('avatarUrl')->nullable();
                $table->string('profileUrl', 500)->nullable();
                $table->text('accessToken')->nullable();
                $table->text('refreshToken')->nullable();
                $table->dateTime('tokenExpiresAt')->nullable();
                $table->dateTime('refreshExpiresAt')->nullable();
                $table->string('scopes', 500)->nullable();
                // e.g. the Facebook Page an Instagram account posts through
                $table->json('meta')->nullable();
                // connected | expired | error
                $table->string('status', 20)->default('connected');
                $table->string('lastError', 500)->nullable();
                $table->dateTime('lastUsedAt')->nullable();
                $table->dateTime('connectedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['brandId', 'platform']);
            });
        }

        if (! Schema::hasTable('studio_media')) {
            Schema::create('studio_media', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                // the project an export or voiceover was made in
                $table->unsignedBigInteger('projectId')->nullable();
                // video | image | audio
                $table->string('kind', 10);
                // record | upload | ai | export | library | voiceover
                $table->string('source', 20);
                $table->string('name', 190);
                $table->string('path', 255)->nullable();
                $table->string('mime', 100)->nullable();
                $table->unsignedBigInteger('sizeBytes')->default(0);
                $table->unsignedInteger('width')->nullable();
                $table->unsignedInteger('height')->nullable();
                $table->unsignedInteger('durationMs')->nullable();
                $table->string('thumbPath', 255)->nullable();
                // uploading | ready | generating | failed
                $table->string('status', 20)->default('ready');
                // AI prompt, music licence + attribution, preset it was made for, original file name
                $table->json('meta')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'kind', 'status']);
                $table->index('projectId');
            });
        }

        if (! Schema::hasTable('studio_uploads')) {
            Schema::create('studio_uploads', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('mediaId');
                $table->string('uploadKey', 64)->unique();
                // s3 (multipart upload) | local (appended file)
                $table->string('driver', 10);
                $table->string('path', 255);
                $table->string('s3UploadId', 255)->nullable();
                // S3 parts: [{PartNumber, ETag}]
                $table->json('parts')->nullable();
                $table->unsignedInteger('chunkSize');
                $table->unsignedBigInteger('totalBytes');
                $table->unsignedBigInteger('receivedBytes')->default(0);
                $table->unsignedInteger('nextPart')->default(1);
                // open | done | aborted
                $table->string('status', 10)->default('open');
                $table->dateTime('expiresAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('studio_projects')) {
            Schema::create('studio_projects', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('brandId')->nullable();
                $table->unsignedBigInteger('themeId')->nullable();
                $table->string('name', 150);
                $table->string('presetKey', 30)->default('tiktok');
                $table->unsignedSmallInteger('width')->default(1080);
                $table->unsignedSmallInteger('height')->default(1920);
                $table->unsignedTinyInteger('fps')->default(30);
                $table->unsignedInteger('maxSeconds')->nullable();
                $table->longText('timeline')->nullable();
                $table->unsignedInteger('durationMs')->default(0);
                $table->string('thumbPath', 255)->nullable();
                $table->unsignedBigInteger('lastExportId')->nullable();
                $table->dateTime('lastOpenedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'updated_at']);
            });
        }

        if (! Schema::hasTable('studio_ai_jobs')) {
            Schema::create('studio_ai_jobs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('mediaId')->nullable();
                // image | video
                $table->string('kind', 10);
                // openai | gemini
                $table->string('provider', 20);
                $table->string('model', 80);
                $table->text('prompt');
                $table->json('params')->nullable();
                $table->string('externalId', 255)->nullable();
                // queued | running | done | failed
                $table->string('status', 10)->default('queued');
                $table->unsignedTinyInteger('progress')->default(0);
                $table->string('error', 500)->nullable();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->dateTime('startedAt')->nullable();
                $table->dateTime('finishedAt')->nullable();
                $table->dateTime('nextCheckAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['status', 'nextCheckAt']);
            });
        }

        if (! Schema::hasTable('studio_posts')) {
            Schema::create('studio_posts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('brandId');
                $table->unsignedBigInteger('mediaId')->nullable();
                $table->string('title', 150)->nullable();
                $table->text('caption')->nullable();
                $table->dateTime('scheduledAt')->nullable();
                // draft | scheduled | publishing | published | partial | failed | canceled
                $table->string('status', 15)->default('draft');
                $table->dateTime('publishedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'scheduledAt']);
            });
        }

        if (! Schema::hasTable('studio_post_targets')) {
            Schema::create('studio_post_targets', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('postId');
                $table->unsignedBigInteger('accountId');
                $table->string('platform', 20);
                // draft | scheduled | publishing | processing | published | failed | canceled
                $table->string('status', 15)->default('scheduled');
                // this platform's own caption, when it differs from the post's
                $table->text('caption')->nullable();
                // YouTube title + privacy, TikTok privacy + mode, Facebook reel/video, ...
                $table->json('options')->nullable();
                $table->string('externalId', 190)->nullable();
                $table->string('externalUrl', 500)->nullable();
                // what an unfinished publish is waiting on (container id, publish id, ...)
                $table->json('processing')->nullable();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->string('lastError', 500)->nullable();
                $table->dateTime('scheduledAt')->nullable();
                $table->dateTime('nextCheckAt')->nullable();
                $table->dateTime('publishedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['status', 'scheduledAt']);
                $table->index('postId');
            });
        }

        $this->seed();
    }

    /** The four looks and three companies the user named, the first time only. */
    private function seed(): void
    {
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');

        if (DB::table('studio_themes')->count() === 0) {
            $themes = [
                // anee.io's own look (see 2026_11_30_200000_anee_glass_theme)
                ['anee', 'anee.io', ['primary' => '#4a7c2a', 'accent' => '#f5c518', 'text' => '#ffffff', 'card' => '#ffffff', 'cardText' => '#14281d', 'label' => '#4a7c2a', 'labelText' => '#ffffff', 'stroke' => '#1a2812'],
                    'Instrument Sans', 'Nunito Sans', 'DID YOU KNOW?', 30, ['card' => 'glass', 'emoji' => '🌱', 'shadow' => true, 'cardOpacity' => 0.96,
                        'longLogo' => 'studio-app/brands/anee-logo-white.png', 'longLogoOnLight' => 'studio-app/brands/anee-logo.png']],
                // dragonscalegames.digital's own look (see 2026_11_30_500000_dragonscale_playful_theme)
                ['dragonscale', 'Dragon Scale Games', ['primary' => '#6f4dff', 'accent' => '#ff4f86', 'text' => '#ffffff', 'card' => '#ffffff', 'cardText' => '#1d1640', 'label' => '#ff4f86', 'labelText' => '#ffffff', 'stroke' => '#1d1640'],
                    'Lilita One', 'Fredoka', 'GAME FACT', 22, ['card' => 'pop', 'emoji' => '🎮', 'shadow' => true, 'glow' => false, 'cardOpacity' => 1]],
                // the game's own look (see 2026_12_01_100000_salpakan_game_theme)
                ['salpakan', 'Salpakan Tactics!', ['primary' => '#3c77e5', 'accent' => '#ffbe1a', 'text' => '#ffffff', 'card' => '#ffffff', 'cardText' => '#1c1832', 'label' => '#fe5a94', 'labelText' => '#ffffff', 'stroke' => '#1c1832'],
                    'Lilita One', 'Fredoka', 'TACTICAL TRIVIA', 18, ['card' => 'arcade', 'emoji' => '🎖️', 'shadow' => true, 'cardOpacity' => 1]],
                // John Tugare's site's own look (see 2026_11_30_600000_johntugare_clean_theme)
                ['johntugare', 'John Tugare', ['primary' => '#f1c40f', 'accent' => '#f7871d', 'text' => '#ffffff', 'card' => '#ffffff', 'cardText' => '#141629', 'label' => '#f1c40f', 'labelText' => '#141629', 'stroke' => '#0b0d1a'],
                    'Raleway', 'Raleway', 'QUICK INSIGHT', 16, ['card' => 'pro', 'emoji' => '💡', 'shadow' => true, 'cardOpacity' => 1]],
            ];
            foreach ($themes as $i => [$key, $name, $colors, $heading, $body, $label, $radius, $style]) {
                DB::table('studio_themes')->insert([
                    'themeKey' => $key, 'name' => $name, 'colors' => json_encode($colors), 'headingFont' => $heading, 'bodyFont' => $body,
                    'triviaLabel' => $label, 'radius' => $radius, 'style' => json_encode($style), 'sortOrder' => $i,
                    'delete_status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        if (DB::table('studio_brands')->count() === 0) {
            $theme = fn (string $key) => DB::table('studio_themes')->where('themeKey', $key)->value('id');
            $brands = [
                ['aneeio', 'anee.io', 'https://anee.io', 'anee', 'anee.io: farm planning, crop schedules and AI tools for Filipino farmers.', '#anee #farming #agriculture'],
                ['johntugare', 'John Tugare', null, 'johntugare', 'John Tugare: a professional sharing insights on business, technology and building ventures.', null],
                ['dragonscalegames', 'Dragon Scale Games', null, 'dragonscale', 'Dragon Scale Games: the studio behind Salpakan Tactics!, a strategy game of hidden ranks.', '#gaming #indiegame #salpakan'],
            ];
            foreach ($brands as $i => [$key, $name, $site, $themeKey, $about, $tags]) {
                DB::table('studio_brands')->insert([
                    'brandKey' => $key, 'name' => $name, 'website' => $site, 'themeId' => $theme($themeKey), 'description' => $about,
                    'defaultHashtags' => $tags, 'sortOrder' => $i, 'delete_status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach (['studio_post_targets', 'studio_posts', 'studio_ai_jobs', 'studio_projects', 'studio_uploads', 'studio_media', 'studio_accounts', 'studio_brands', 'studio_themes', 'studio_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
