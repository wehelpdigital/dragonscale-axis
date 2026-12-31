<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn > Comments as a comments manager (2026-12-31, the owner: "in FB we have comments manager,
 * we want the same for LinkedIn so that you can check comments, and auto write comments based on the
 * comment thread and approve it to post"):
 *  - linkedin_settings.commentsAiAll: the AI writes a reply for every new comment no rule answers,
 *    for the admin to approve (on for everyone; switchable on LinkedIn > Comments).
 *  - linkedin_comments.thread: the other comments on the post when it was read (who, what, a reply or
 *    not, the one it answers), so the AI writes for the conversation, not the comment alone.
 *  - aiDraft (the AI's own words, to tell an edit from an approval as written), aiNote (the admin's note
 *    for "Write again"), aiSkip / aiWhy (the AI's advice to skip, and why), draftedAt.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('linkedin_settings') && ! Schema::hasColumn('linkedin_settings', 'commentsAiAll')) {
            Schema::table('linkedin_settings', function (Blueprint $t) {
                $t->boolean('commentsAiAll')->default(true);
            });
        }
        if (! Schema::hasTable('linkedin_comments')) {
            return;
        }
        Schema::table('linkedin_comments', function (Blueprint $t) {
            if (! Schema::hasColumn('linkedin_comments', 'thread')) {
                $t->json('thread')->nullable();
            }
            if (! Schema::hasColumn('linkedin_comments', 'aiDraft')) {
                $t->text('aiDraft')->nullable();
            }
            if (! Schema::hasColumn('linkedin_comments', 'aiNote')) {
                $t->string('aiNote', 500)->nullable();
            }
            if (! Schema::hasColumn('linkedin_comments', 'aiSkip')) {
                $t->boolean('aiSkip')->default(false);
            }
            if (! Schema::hasColumn('linkedin_comments', 'aiWhy')) {
                $t->string('aiWhy', 400)->nullable();
            }
            if (! Schema::hasColumn('linkedin_comments', 'draftedAt')) {
                $t->dateTime('draftedAt')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('linkedin_comments')) {
            Schema::table('linkedin_comments', function (Blueprint $t) {
                foreach (['thread', 'aiDraft', 'aiNote', 'aiSkip', 'aiWhy', 'draftedAt'] as $c) {
                    if (Schema::hasColumn('linkedin_comments', $c)) {
                        $t->dropColumn($c);
                    }
                }
            });
        }
        if (Schema::hasTable('linkedin_settings') && Schema::hasColumn('linkedin_settings', 'commentsAiAll')) {
            Schema::table('linkedin_settings', function (Blueprint $t) {
                $t->dropColumn('commentsAiAll');
            });
        }
    }
};
