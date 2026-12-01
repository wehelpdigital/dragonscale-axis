<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn > Engage (2026-12-02): "if post can't find anything to comment on in
 * the prospect list, then next step is to search for current contacts just to
 * increase engagement." The admin's own 1st-degree connections, read from
 * LinkedIn by the extension, so Engage can comment on their posts when the
 * campaigns' people have nothing to comment on.
 *
 * linkedin_contacts: one row per connection (unique usersId + profileId).
 * linkedin_engagements.contactId: the connection a comment is for (campaign
 * comments keep prospectId). linkedin_settings: engageContacts (on, as asked),
 * contactsStart (the next page of the connections list to read) and
 * contactsSyncedAt (when the whole list was last read to the end).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('linkedin_contacts')) {
            Schema::create('linkedin_contacts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->string('profileId', 80);
                $table->string('publicId', 120)->nullable();
                $table->string('firstName', 100)->nullable();
                $table->string('lastName', 100)->nullable();
                $table->string('headline', 500)->nullable();
                $table->dateTime('connectedAt')->nullable();
                $table->dateTime('postsCheckedAt')->nullable();
                $table->dateTime('lastEngagedAt')->nullable();
                $table->dateTime('lockedUntil')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['usersId', 'profileId']);
                $table->index(['usersId', 'postsCheckedAt']);
            });
        }
        if (Schema::hasTable('linkedin_engagements') && ! Schema::hasColumn('linkedin_engagements', 'contactId')) {
            Schema::table('linkedin_engagements', function (Blueprint $table) {
                $table->unsignedBigInteger('contactId')->nullable()->after('prospectId')->index();
            });
        }
        if (Schema::hasTable('linkedin_settings')) {
            Schema::table('linkedin_settings', function (Blueprint $table) {
                if (! Schema::hasColumn('linkedin_settings', 'engageContacts')) {
                    $table->boolean('engageContacts')->default(true)->after('engageEnabled');
                }
                if (! Schema::hasColumn('linkedin_settings', 'contactsStart')) {
                    $table->unsignedInteger('contactsStart')->default(0)->after('engageContacts');
                }
                if (! Schema::hasColumn('linkedin_settings', 'contactsSyncedAt')) {
                    $table->dateTime('contactsSyncedAt')->nullable()->after('contactsStart');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('linkedin_settings')) {
            Schema::table('linkedin_settings', function (Blueprint $table) {
                foreach (['contactsSyncedAt', 'contactsStart', 'engageContacts'] as $column) {
                    if (Schema::hasColumn('linkedin_settings', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
        if (Schema::hasTable('linkedin_engagements') && Schema::hasColumn('linkedin_engagements', 'contactId')) {
            Schema::table('linkedin_engagements', function (Blueprint $table) {
                $table->dropIndex(['contactId']);
                $table->dropColumn('contactId');
            });
        }
        Schema::dropIfExists('linkedin_contacts');
    }
};
