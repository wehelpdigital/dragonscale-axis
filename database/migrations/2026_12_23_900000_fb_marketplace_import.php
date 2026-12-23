<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-23): what is on Facebook already is brought into
 * DS AXIS when the manager is first opened (and again with "Check Facebook again"), through
 * the Sharer extension 1.13.0:
 *
 *   fbm_listings   the listings on "Your listings" (Facebook's own, or ones DS AXIS put up):
 *                  importedAt, Facebook's own words for it (fbStatus), when it was last seen
 *                  there, its page read for the words and photos (needsDetails ...), and the
 *                  photos still to download from Facebook (photoUrls)
 *   fbm_threads    the chats that were there before: importedAt, read quietly once (importRead:
 *                  no flow answers what was written before), and whether the buyer's last
 *                  message waits for an answer (unanswered)
 *   fbm_messages   imported: read from a chat that was there before (no time of its own)
 *   fbm_settings   where the import is (importState ...) and when "Your listings" was read
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fbm_listings') && ! Schema::hasColumn('fbm_listings', 'importedAt')) {
            Schema::table('fbm_listings', function (Blueprint $table) {
                $table->dateTime('importedAt')->nullable();
                // Facebook's own words for it on "Your listings": Active, Sold, Pending...
                $table->string('fbStatus', 60)->nullable();
                $table->dateTime('fbSeenAt')->nullable();
                // its Marketplace page is read (the words, condition, category, place, photos)
                $table->boolean('needsDetails')->default(false);
                $table->unsignedTinyInteger('detailsTries')->default(0);
                $table->dateTime('detailsStepAt')->nullable();
                $table->dateTime('detailsAt')->nullable();
                // the photos' addresses on Facebook still to download (fb:marketplace)
                $table->json('photoUrls')->nullable();
            });
        }
        if (Schema::hasTable('fbm_threads') && ! Schema::hasColumn('fbm_threads', 'importedAt')) {
            Schema::table('fbm_threads', function (Blueprint $table) {
                $table->dateTime('importedAt')->nullable();
                $table->boolean('importRead')->default(false);
                $table->boolean('unanswered')->default(false);
            });
        }
        if (Schema::hasTable('fbm_messages') && ! Schema::hasColumn('fbm_messages', 'imported')) {
            Schema::table('fbm_messages', function (Blueprint $table) {
                $table->boolean('imported')->default(false);
            });
        }
        if (Schema::hasTable('fbm_settings') && ! Schema::hasColumn('fbm_settings', 'importState')) {
            Schema::table('fbm_settings', function (Blueprint $table) {
                // null (not asked yet: it starts by itself) | listings | inbox | chats | done
                $table->string('importState', 20)->nullable();
                $table->dateTime('importStartedAt')->nullable();
                $table->dateTime('importDoneAt')->nullable();
                $table->dateTime('importStepAt')->nullable();
                $table->unsignedTinyInteger('importTries')->default(0);
                $table->string('importNote', 500)->nullable();
                // the counts of the last import: {listings, newListings, chats, newChats}
                $table->json('importCounts')->nullable();
                $table->dateTime('listingsReadAt')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach ([
            'fbm_listings' => ['importedAt', 'fbStatus', 'fbSeenAt', 'needsDetails', 'detailsTries', 'detailsStepAt', 'detailsAt', 'photoUrls'],
            'fbm_threads' => ['importedAt', 'importRead', 'unanswered'],
            'fbm_messages' => ['imported'],
            'fbm_settings' => ['importState', 'importStartedAt', 'importDoneAt', 'importStepAt', 'importTries', 'importNote', 'importCounts', 'listingsReadAt'],
        ] as $table => $cols) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $cols[0])) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($cols));
            }
        }
    }
};
