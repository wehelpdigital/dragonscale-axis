<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Games: Tupad Run (2026-12-30), game key "tupad", the studio's street-sweeping
 * runner for Android. It has no game server: the app talks to DS AXIS itself
 * (/api/tupad/v1), so its rows are written here as players play.
 *
 *   games_players          gains what a game DS AXIS hosts needs: the device the
 *                          player started on (deviceId), their Google account
 *                          (googleSub), the app's token (apiTokenHash to look it
 *                          up, apiTokenEnc to hand the same token to their other
 *                          phones), the app version, the kid they run as, how far
 *                          they got (levelReached), scores, trash swept, pay
 *                          earned, time played, ads seen and their cloud save
 *   games_player_activity  gains adsShown (ads the player saw that day)
 *   games_runs             every run the app reports: level, map, how it ended,
 *                          score, trash, pay, seconds (isFlagged: a score too big
 *                          for its time, kept but off the rankings)
 *   games_ad_daily         ads shown and failed per day, placement and platform
 *   games_site_games       the studio website lists Tupad Run as coming soon
 *
 * Salpakan's rows are untouched: the new players columns are empty for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('games_players') && ! Schema::hasColumn('games_players', 'deviceId')) {
            Schema::table('games_players', function (Blueprint $table) {
                $table->string('deviceId', 64)->nullable()->after('remotePlayerId');
                $table->string('googleSub', 64)->nullable()->after('deviceId');
                $table->string('apiTokenHash', 64)->nullable()->after('googleSub');
                $table->text('apiTokenEnc')->nullable()->after('apiTokenHash');
                $table->string('appVersion', 20)->nullable()->after('lastPlatform');
                $table->string('characterKey', 10)->nullable()->after('appVersion');
                $table->unsignedSmallInteger('levelReached')->default(0)->after('xp');
                $table->unsignedInteger('bestScore')->default(0)->after('levelReached');
                $table->unsignedBigInteger('totalScore')->default(0)->after('bestScore');
                $table->unsignedBigInteger('trashCollected')->default(0)->after('totalScore');
                $table->unsignedBigInteger('moneyEarned')->default(0)->after('trashCollected');
                $table->unsignedBigInteger('secondsPlayed')->default(0)->after('moneyEarned');
                $table->unsignedInteger('adsShown')->default(0)->after('secondsPlayed');
                $table->mediumText('saveJson')->nullable()->after('adsShown');
                $table->dateTime('saveUpdatedAt')->nullable()->after('saveJson');

                $table->index(['gameKey', 'deviceId']);
                $table->index(['gameKey', 'googleSub']);
                $table->index('apiTokenHash');
                $table->index(['gameKey', 'bestScore']);
                $table->index(['gameKey', 'levelReached']);
            });
        }

        if (Schema::hasTable('games_player_activity') && ! Schema::hasColumn('games_player_activity', 'adsShown')) {
            Schema::table('games_player_activity', function (Blueprint $table) {
                $table->unsignedInteger('adsShown')->default(0)->after('minutesPlayed');
            });
        }

        if (! Schema::hasTable('games_runs')) {
            Schema::create('games_runs', function (Blueprint $table) {
                $table->id();
                $table->string('gameKey', 40);
                $table->unsignedBigInteger('remotePlayerId');
                $table->unsignedSmallInteger('level')->default(1);
                $table->string('mapKey', 40)->nullable();
                $table->enum('result', ['cleared', 'died', 'quit'])->default('died');
                $table->string('caughtBy', 40)->nullable();
                $table->unsignedInteger('score')->default(0);
                $table->unsignedInteger('trash')->default(0);
                $table->unsignedInteger('money')->default(0);
                $table->unsignedInteger('seconds')->default(0);
                $table->string('characterKey', 10)->nullable();
                $table->string('platform', 20)->nullable();
                $table->string('appVersion', 20)->nullable();
                $table->boolean('isFlagged')->default(false);
                $table->dateTime('endedAt');
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->index(['gameKey', 'endedAt']);
                $table->index(['gameKey', 'remotePlayerId', 'endedAt']);
                $table->index(['gameKey', 'level', 'result']);
                $table->index(['gameKey', 'score']);
            });
        }

        if (! Schema::hasTable('games_ad_daily')) {
            Schema::create('games_ad_daily', function (Blueprint $table) {
                $table->id();
                $table->string('gameKey', 40);
                $table->date('statDate');
                $table->string('placement', 20);
                $table->string('platform', 20)->default('android');
                $table->unsignedInteger('shown')->default(0);
                $table->unsignedInteger('failed')->default(0);
                $table->timestamps();

                $table->unique(['gameKey', 'statDate', 'placement', 'platform'], 'games_ad_daily_unique');
            });
        }

        $this->listOnTheWebsite();
    }

    /** The studio website lists Tupad Run as coming soon (once: an entry already there is left as it is). */
    private function listOnTheWebsite(): void
    {
        if (! Schema::hasTable('games_site_games') || DB::table('games_site_games')->where('gameKey', 'tupad')->exists()) {
            return;
        }
        $json = fn ($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');

        DB::table('games_site_games')->insert([
            'gameKey' => 'tupad',
            'slug' => 'tupad-run',
            'name' => 'Tupad Run',
            'tagline' => 'Grab your walis. Sweep the street. Run for your life.',
            'summary' => 'A street-sweeping runner from the Philippines. Grab your walis tingting and dustpan, sweep every bit of litter off the road, and run: stray dogs, a tikbalang, a crocodile in the flood, the ash cloud of a volcano, a typhoon, a police chase and one very hungry shark are right behind you.',
            'description' => null,   // the website's own copy
            'genre' => 'Runner · 1 player',
            'status' => 'coming_soon',
            'playUrl' => null,
            'accent' => '#ff7a1a',
            'logoImage' => '/images/games/tupad-run/logo.webp',
            'heroImage' => '/images/games/tupad-run/hero.webp',
            'platforms' => $json([['key' => 'android', 'status' => 'soon', 'url' => '']]),
            'features' => $json([]),      // empty: the website shows its own
            'screenshots' => $json([]),
            'sortOrder' => ((int) DB::table('games_site_games')->max('sortOrder')) + 1,
            'delete_status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        if (Schema::hasTable('games_site_games')) {
            DB::table('games_site_games')->where('gameKey', 'tupad')->delete();
        }
        Schema::dropIfExists('games_ad_daily');
        Schema::dropIfExists('games_runs');
        if (Schema::hasColumn('games_player_activity', 'adsShown')) {
            Schema::table('games_player_activity', fn (Blueprint $table) => $table->dropColumn('adsShown'));
        }
        if (Schema::hasColumn('games_players', 'deviceId')) {
            Schema::table('games_players', function (Blueprint $table) {
                $table->dropIndex(['gameKey', 'deviceId']);
                $table->dropIndex(['gameKey', 'googleSub']);
                $table->dropIndex(['apiTokenHash']);
                $table->dropIndex(['gameKey', 'bestScore']);
                $table->dropIndex(['gameKey', 'levelReached']);
                $table->dropColumn(['deviceId', 'googleSub', 'apiTokenHash', 'apiTokenEnc', 'appVersion', 'characterKey', 'levelReached',
                    'bestScore', 'totalScore', 'trashCollected', 'moneyEarned', 'secondsPlayed', 'adsShown', 'saveJson', 'saveUpdatedAt']);
            });
        }
    }
};
