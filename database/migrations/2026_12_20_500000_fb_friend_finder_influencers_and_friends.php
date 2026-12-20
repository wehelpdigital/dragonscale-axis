<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Friend finder, two divisions (2026-12-20).
 *
 * Influencers in groups: who gets a request is a professional account with at least 15,000
 * followers that posted every week on average over the last two months (all of it settable).
 * Friends of friends: the friends lists of the admin's own friends are read for people with
 * many friends or followers whose work and posts are about the topics picked (the AI checks).
 * Each division has its own batches and flow and can run beside the other; the pace (requests
 * a day, gaps, hours, days off, open requests, checks, cancelling) is one for the account.
 *
 *  fbf_settings   the rules of each division, the friends' lists read a day, when the
 *                 admin's own friends list was last read; cancelled after 15 days now
 *  fbf_batches    source: groups | friends, and its own topics and rules (null: the Settings')
 *  fbf_friends    the admin's own friends: whose list can be read, and when it was
 *  fbf_scans      a friend's list too (kind, friendId), no group then
 *  fbf_people     professional, posts a week, last post; how they are connected (friendId,
 *                 mutual friends), the topics they match, and why they were left out (skipCode)
 *
 * People who passed the old rules (1,000 followers) and were not asked yet are read again by
 * the new ones; the ones known to have fewer than 15,000 followers are left out. Guarded, so
 * it is safe to run twice.
 */
return new class extends Migration
{
    private const FOLLOWERS = 15000;

    public function up(): void
    {
        if (! Schema::hasTable('fbf_people') || ! Schema::hasTable('fbf_batches')) {
            return; // the friend finder itself is not installed
        }

        $first = ! Schema::hasColumn('fbf_settings', 'minPostsWeek');
        if ($first) {
            Schema::table('fbf_settings', function (Blueprint $table) {
                // influencers in groups
                $table->boolean('needPro')->default(true);                       // a professional account (creator) only
                $table->decimal('minPostsWeek', 4, 1)->default(1);               // posts a week on average; 0: not asked
                $table->unsignedTinyInteger('activeWeeks')->default(8);          // over the last this many weeks (both divisions)
                // friends of friends: enough followers OR enough friends
                $table->unsignedInteger('fofMinFollowers')->default(5000);
                $table->unsignedInteger('fofMinFriends')->default(3000);
                $table->boolean('fofNeedPro')->default(false);
                $table->decimal('fofMinPostsWeek', 4, 1)->default(0);
                $table->unsignedTinyInteger('fofScoreMin')->default(70);
                $table->unsignedTinyInteger('listsPerDay')->default(2);          // friends' lists read a day
                $table->dateTime('myFriendsReadAt')->nullable();
            });
            Schema::table('fbf_settings', function (Blueprint $table) {
                $table->unsignedInteger('minFollowers')->default(self::FOLLOWERS)->change();
                $table->unsignedSmallInteger('cancelAfterDays')->default(15)->change();
            });
        }

        if (! Schema::hasColumn('fbf_batches', 'source')) {
            Schema::table('fbf_batches', function (Blueprint $table) {
                $table->string('source', 12)->default('groups');                 // groups | friends
                $table->json('topics')->nullable();                              // friends of friends: ["Agriculture", ...]
                $table->boolean('needPro')->nullable();                          // null: the Settings'
                $table->decimal('minPostsWeek', 4, 1)->nullable();               // null: the Settings'
                $table->unsignedInteger('minFriends')->nullable();               // friends of friends; null: the Settings'
            });
        }

        if (! Schema::hasTable('fbf_friends')) {
            Schema::create('fbf_friends', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('fbKey', 120);                                    // profile id or username, lower case
                $table->string('profileUrl', 500);
                $table->string('name', 190)->nullable();
                $table->string('about', 300)->nullable();                        // the line under their name (work, mutual friends)
                $table->unsignedBigInteger('personId')->nullable();              // the fbf_people row, when the finder made the friend
                $table->unsignedTinyInteger('score')->nullable();                // that person's AI score
                $table->string('listState', 10)->nullable();                     // null: not tried | open | hidden | missing
                $table->dateTime('listReadAt')->nullable();
                $table->unsignedInteger('listPeople')->default(0);               // people seen in their list, all reads
                $table->dateTime('seenAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['usersId', 'fbKey']);
            });
        }

        if (! Schema::hasColumn('fbf_scans', 'kind')) {
            Schema::table('fbf_scans', function (Blueprint $table) {
                $table->unsignedBigInteger('groupId')->nullable()->change();
            });
            Schema::table('fbf_scans', function (Blueprint $table) {
                $table->string('kind', 10)->default('group');                    // group | friend (a friend's list) | mine (the admin's own)
                $table->unsignedBigInteger('friendId')->nullable();              // fbf_friends.id
            });
        }

        if (! Schema::hasColumn('fbf_people', 'skipCode')) {
            Schema::table('fbf_people', function (Blueprint $table) {
                $table->unsignedBigInteger('friendId')->nullable();              // the friend whose list they were in
                $table->unsignedInteger('mutualFriends')->nullable();
                $table->unsignedSmallInteger('hint')->default(0);                // who to read first in a friends list
                $table->decimal('postsWeek', 5, 1)->nullable();                  // posts a week over activeWeeks
                $table->unsignedTinyInteger('weeksPosted')->nullable();          // in how many of those weeks
                $table->dateTime('lastPostAt')->nullable();
                $table->json('topics')->nullable();                              // the batch's topics they match (the AI)
                $table->string('skipCode', 12)->nullable();                      // relation | pro | reach | posts | unread | score | admin | missing | self
                $table->unsignedBigInteger('adoptedFrom')->nullable();           // the batch that left them out before this one took them
            });
        }

        if ($first) {
            $this->newRules();
        }
        $this->friendsMade();
    }

    /** What the old rules let through and was not asked yet goes by the new ones. */
    private function newRules(): void
    {
        $now = now('Asia/Manila');
        DB::table('fbf_settings')->where('minFollowers', '<', self::FOLLOWERS)->update(['minFollowers' => self::FOLLOWERS]);
        DB::table('fbf_settings')->where('cancelAfterDays', 14)->update(['cancelAfterDays' => 15]);
        DB::table('fbf_batches')->where('status', '!=', 'done')->where('minFollowers', '<', self::FOLLOWERS)->update(['minFollowers' => null]);

        // why each was left out, for the pages
        $skipped = fn () => DB::table('fbf_people')->where('status', 'skipped')->whereNull('skipCode');
        $skipped()->whereNotNull('scoredAt')->where('skipReason', 'like', 'AI score%')->update(['skipCode' => 'score']);
        $skipped()->where('skipReason', 'like', '%(fewer than%')->update(['skipCode' => 'reach']);
        $skipped()->where('skipReason', 'Left out by you.')->update(['skipCode' => 'admin']);
        $skipped()->where('skipReason', 'like', 'The profile is not available%')->update(['skipCode' => 'missing']);
        $skipped()->where('skipReason', 'This is your own profile.')->update(['skipCode' => 'self']);
        $skipped()->update(['skipCode' => 'relation']);

        foreach (DB::table('fbf_settings')->get(['usersId', 'scoreMin']) as $s) {
            // (someone under the score is in line only because the admin put them there: kept, whatever the rules)
            DB::table('fbf_people')->where('usersId', $s->usersId)->where('status', 'queued')->where('score', '<', $s->scoreMin)->update(['skipCode' => 'forced']);
            $waiting = fn () => DB::table('fbf_people')->where('usersId', $s->usersId)->where('delete_status', 'active')
                ->where(fn ($q) => $q->where('status', 'looked')->orWhere(fn ($q) => $q->where('status', 'queued')->where('score', '>=', $s->scoreMin)));
            $out = 0;
            foreach ($waiting()->whereNotNull('followers')->where('followers', '<', self::FOLLOWERS)->get(['id', 'followers']) as $p) {
                DB::table('fbf_people')->where('id', $p->id)->update(['status' => 'skipped', 'skipCode' => 'reach',
                    'skipReason' => number_format($p->followers) . ' followers (fewer than ' . number_format(self::FOLLOWERS) . ').', 'updated_at' => $now]);
                $out++;
            }
            $again = $waiting()->update(['status' => 'found', 'attempts' => 0, 'lookedAt' => null, 'score' => null, 'scoreInfluence' => null,
                'scoreFit' => null, 'scoreReason' => null, 'scoredAt' => null, 'lastError' => null, 'updated_at' => $now]);
            if ($out || $again) {
                DB::table('fbf_log')->insert(['usersId' => $s->usersId, 'kind' => 'settings', 'at' => $now, 'created_at' => $now, 'updated_at' => $now,
                    'message' => 'New rules for influencers (professional, ' . number_format(self::FOLLOWERS) . '+ followers, posting every week): ' . $out
                        . ' waiting people left out, ' . $again . ' to be read again.']);
            }
        }
    }

    /** The friends the finder already made are friends whose lists can be read. */
    private function friendsMade(): void
    {
        $now = now('Asia/Manila');
        foreach (DB::table('fbf_people')->where('status', 'accepted')->where('delete_status', 'active')->orderBy('id')
            ->get(['id', 'usersId', 'fbKey', 'profileUrl', 'name', 'work', 'score']) as $p) {
            DB::table('fbf_friends')->insertOrIgnore(['usersId' => $p->usersId, 'fbKey' => $p->fbKey, 'profileUrl' => $p->profileUrl, 'name' => $p->name,
                'about' => $p->work, 'personId' => $p->id, 'score' => $p->score, 'seenAt' => $now, 'delete_status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        $drop = [
            'fbf_people' => ['friendId', 'mutualFriends', 'hint', 'postsWeek', 'weeksPosted', 'lastPostAt', 'topics', 'skipCode', 'adoptedFrom'],
            'fbf_scans' => ['kind', 'friendId'],
            'fbf_batches' => ['source', 'topics', 'needPro', 'minPostsWeek', 'minFriends'],
            'fbf_settings' => ['needPro', 'minPostsWeek', 'activeWeeks', 'fofMinFollowers', 'fofMinFriends', 'fofNeedPro', 'fofMinPostsWeek', 'fofScoreMin', 'listsPerDay', 'myFriendsReadAt'],
        ];
        foreach ($drop as $name => $columns) {
            if (Schema::hasTable($name)) {
                $have = array_values(array_filter($columns, fn ($c) => Schema::hasColumn($name, $c)));
                if ($have) {
                    Schema::table($name, fn (Blueprint $table) => $table->dropColumn($have));
                }
            }
        }
        Schema::dropIfExists('fbf_friends');
    }
};
