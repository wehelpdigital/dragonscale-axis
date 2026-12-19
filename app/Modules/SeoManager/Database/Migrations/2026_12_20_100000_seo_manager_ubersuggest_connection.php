<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SEO Manager (2026-12-20): the official connection to Ubersuggest (its MCP server, signed in
 * once with OAuth), so the automatic research asks Ubersuggest directly instead of opening its
 * pages in Chrome.
 *
 *  - seo_settings: the connection (encrypted), whose account it is, and what is wrong with it.
 *  - seo_ext_jobs: how often a look-up was tried, and not before when it is tried again (some
 *    reports take Ubersuggest a little while to prepare).
 *  - seo_research: researches that failed the old way say what to do now, not to check Chrome.
 *
 * Only adds what is missing, so it can run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_settings')) {
            Schema::table('seo_settings', function (Blueprint $table) {
                if (!Schema::hasColumn('seo_settings', 'ubAuth')) {
                    $table->text('ubAuth')->nullable();                   // {clientId, accessToken, refreshToken, expiresAt}, encrypted
                }
                if (!Schema::hasColumn('seo_settings', 'ubEmail')) {
                    $table->string('ubEmail', 190)->nullable();
                }
                if (!Schema::hasColumn('seo_settings', 'ubConnectedAt')) {
                    $table->timestamp('ubConnectedAt')->nullable();
                }
                if (!Schema::hasColumn('seo_settings', 'ubError')) {
                    $table->string('ubError', 300)->nullable();           // e.g. Ubersuggest ended the sign-in
                }
            });
        }

        if (Schema::hasTable('seo_ext_jobs')) {
            Schema::table('seo_ext_jobs', function (Blueprint $table) {
                if (!Schema::hasColumn('seo_ext_jobs', 'tries')) {
                    $table->unsignedTinyInteger('tries')->default(0);
                }
                if (!Schema::hasColumn('seo_ext_jobs', 'nextAt')) {
                    $table->timestamp('nextAt')->nullable();
                }
            });
        }

        if (Schema::hasTable('seo_research')) {
            DB::table('seo_research')->where('status', 'failed')->where('error', 'like', '%SEO Helper%')->update([
                'error' => 'Nothing came in: Ubersuggest moved its website, so the Chrome extension could not read it. Connect Ubersuggest in Settings, then press Research now.',
            ]);
        }
    }

    public function down(): void
    {
        foreach (['seo_settings' => ['ubAuth', 'ubEmail', 'ubConnectedAt', 'ubError'], 'seo_ext_jobs' => ['tries', 'nextAt']] as $t => $cols) {
            foreach ($cols as $c) {
                if (Schema::hasTable($t) && Schema::hasColumn($t, $c)) {
                    Schema::table($t, fn (Blueprint $table) => $table->dropColumn($c));
                }
            }
        }
    }
};
