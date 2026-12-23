<?php

use App\Services\FbMarketplace\FbmImport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-24, the user: "reply flows are per product ... also in the listing we can
 * manually tag it in the system as not needed ... an inventory feature ... listings in marketplace get expired ...
 * a link to the profile of that user ... recheck the structure of marketplace"):
 *
 *   fbm_listings  notNeeded (+At): hidden from the manager, never read again from Facebook, no flow answers its chats;
 *                 inboxAfterFlow: its chats show in the Inbox only once its flow shows them to you (or hands them over);
 *                 stock / soldCount: the inventory (stock null: not counted), fbSync: Facebook follows it (sold when
 *                 none are left, available again when there are); fbExpired: Facebook offers to renew it;
 *                 renewedAt; cardAction / cardStepAt / cardTries / cardError: a press on its card on Your listings
 *                 (renew, sold, available) waiting for the extension, and why the last one did not work
 *   fbm_flows     listingId: the listing whose chats the flow answers (one flow a listing)
 *   fbm_threads   shownAt: in the Inbox since (a flow's "Show in my inbox", a hand-over, you answering);
 *                 the buyer's profile on Facebook (buyerProfileUrl, buyerFbId) and what their Marketplace profile
 *                 shows (buyerInfo: rating, joined, where ...), read once (buyerInfoAt, buyerTries, buyerStepAt)
 *
 * Then: a flow a listing had (fbm_listings.flowId) becomes that listing's own (a copy for each further listing that
 * shared it), and "listings" that were only Facebook's buttons ("Promote now", "Promote again") are taken out.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbm_listings') || ! Schema::hasTable('fbm_flows') || ! Schema::hasTable('fbm_threads')) {
            return;
        }
        if (! Schema::hasColumn('fbm_listings', 'notNeeded')) {
            Schema::table('fbm_listings', function (Blueprint $table) {
                $table->boolean('notNeeded')->default(false);
                $table->dateTime('notNeededAt')->nullable();
                $table->boolean('inboxAfterFlow')->default(false);
                // how many you have (null: not counted) and how many went
                $table->unsignedInteger('stock')->nullable();
                $table->unsignedInteger('soldCount')->default(0);
                $table->boolean('fbSync')->default(false);
                $table->boolean('fbExpired')->default(false);
                $table->dateTime('renewedAt')->nullable();
                $table->string('cardAction', 20)->nullable();
                $table->dateTime('cardStepAt')->nullable();
                $table->unsignedTinyInteger('cardTries')->default(0);
                $table->string('cardError', 300)->nullable();
                $table->index(['usersId', 'notNeeded']);
            });
        }
        if (! Schema::hasColumn('fbm_flows', 'listingId')) {
            Schema::table('fbm_flows', function (Blueprint $table) {
                $table->unsignedBigInteger('listingId')->nullable();
                $table->index(['usersId', 'listingId']);
            });
        }
        if (! Schema::hasColumn('fbm_threads', 'shownAt')) {
            Schema::table('fbm_threads', function (Blueprint $table) {
                $table->dateTime('shownAt')->nullable();
                $table->string('buyerProfileUrl', 500)->nullable();
                $table->string('buyerFbId', 40)->nullable();
                $table->json('buyerInfo')->nullable();
                $table->dateTime('buyerInfoAt')->nullable();
                $table->unsignedTinyInteger('buyerTries')->default(0);
                $table->dateTime('buyerStepAt')->nullable();
            });
        }

        $now = now('Asia/Manila')->format('Y-m-d H:i:s');
        // each listing's flow becomes its own (the first listing keeps the flow, the others get a copy)
        $taken = [];
        foreach (DB::table('fbm_listings')->where('delete_status', 'active')->whereNotNull('flowId')->orderBy('id')->get(['id', 'usersId', 'flowId', 'title']) as $l) {
            $f = DB::table('fbm_flows')->where('id', $l->flowId)->where('usersId', $l->usersId)->where('delete_status', 'active')->first();
            if (! $f) {
                continue;
            }
            if ($f->listingId === null && ! isset($taken[$f->id])) {
                DB::table('fbm_flows')->where('id', $f->id)->update(['listingId' => $l->id, 'updated_at' => $now]);
                $taken[$f->id] = true;

                continue;
            }
            if (DB::table('fbm_flows')->where('listingId', $l->id)->where('delete_status', 'active')->exists()) {
                continue;
            }
            DB::table('fbm_flows')->insert(['usersId' => $f->usersId, 'name' => mb_substr($f->name, 0, 160), 'graph' => $f->graph, 'isOn' => $f->isOn,
                'isDefault' => false, 'listingId' => $l->id, 'delete_status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        }
        // no flow answers every listing any more
        DB::table('fbm_flows')->update(['isDefault' => false]);

        // "listings" that were Facebook's own buttons on a card (Sharer 1.14.2 took "Promote now" for a title)
        foreach (DB::table('fbm_listings')->where('delete_status', 'active')->whereNotNull('importedAt')->get(['id', 'usersId', 'title']) as $l) {
            if (! FbmImport::notTitle((string) $l->title)) {
                continue;
            }
            $model = \App\Models\FbmListing::find($l->id);
            if ($model) {
                try {
                    FbmImport::takeOut((int) $l->usersId, $model, 'it was one of Facebook\'s buttons on a card ("' . mb_substr((string) $l->title, 0, 40) . '"), not a listing');
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
    }

    public function down(): void
    {
        // the columns stay: what they hold is the admin's
    }
};
