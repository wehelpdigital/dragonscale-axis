<?php

use App\Services\Linkedin\Flows\LinkedinFlowConversion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn > Campaigns and Engage folded into Flows (2026-12-15: "in linkedin, looks like
 * campaign and engage is redundante with the idea of flows so put all of these process in
 * flows and make sure it still works").
 *
 *  - linkedin_flows.kind: people (a person goes through the steps) | posts (the one
 *    "Comment on people's posts" flow: Engage's settings, pool-based, no per-person runs).
 *  - linkedin_campaigns.flowId: a campaign row is now the search record of the people flow
 *    whose Start step is "People from a LinkedIn search" (the search machinery is unchanged).
 *  - linkedin_campaigns.engageWhileOff: the comment flow goes on commenting on the search's
 *    people while its flow is off (the Start's "Keep commenting while this flow is off"; set by
 *    the move for a running campaign while Outreach was off and Engage on, as it was then).
 *  - linkedin_settings.flowsConvertedAt: when this admin's campaigns and Engage were moved.
 *
 * Then every campaign becomes a flow (same settings, same on/off, its people carried on at
 * the matching step) and Engage's settings become the comment flow (LinkedinFlowConversion;
 * idempotent: an admin already moved is skipped, linkedin:run finishes any left over).
 * Nothing is dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('linkedin_flows') && ! Schema::hasColumn('linkedin_flows', 'kind')) {
            Schema::table('linkedin_flows', function (Blueprint $table) {
                $table->string('kind', 10)->default('people');          // people | posts
            });
        }
        if (Schema::hasTable('linkedin_campaigns') && ! Schema::hasColumn('linkedin_campaigns', 'flowId')) {
            Schema::table('linkedin_campaigns', function (Blueprint $table) {
                $table->unsignedBigInteger('flowId')->nullable();
                $table->index('flowId', 'linkedin_campaigns_flow_idx');
            });
        }
        if (Schema::hasTable('linkedin_campaigns') && ! Schema::hasColumn('linkedin_campaigns', 'engageWhileOff')) {
            Schema::table('linkedin_campaigns', function (Blueprint $table) {
                $table->boolean('engageWhileOff')->default(false);
            });
        }
        if (Schema::hasTable('linkedin_settings') && ! Schema::hasColumn('linkedin_settings', 'flowsConvertedAt')) {
            Schema::table('linkedin_settings', function (Blueprint $table) {
                $table->dateTime('flowsConvertedAt')->nullable();
            });
        }

        if (Schema::hasTable('linkedin_campaigns') && Schema::hasTable('linkedin_flows') && Schema::hasTable('linkedin_settings')) {
            LinkedinFlowConversion::run();
        }
    }

    public function down(): void
    {
        // The moved flows stay (they hold the people's progress); only the new columns go.
        foreach (['linkedin_flows' => 'kind', 'linkedin_settings' => 'flowsConvertedAt', 'linkedin_campaigns' => 'engageWhileOff'] as $table => $column) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
        if (Schema::hasTable('linkedin_campaigns') && Schema::hasColumn('linkedin_campaigns', 'flowId')) {
            Schema::table('linkedin_campaigns', function (Blueprint $table) {
                $table->dropIndex('linkedin_campaigns_flow_idx');
                $table->dropColumn('flowId');
            });
        }
    }
};
