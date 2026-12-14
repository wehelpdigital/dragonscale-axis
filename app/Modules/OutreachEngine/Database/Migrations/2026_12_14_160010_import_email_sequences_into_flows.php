<?php

use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every account that has an Email Flow sequence (Email 1 + follow-ups) gets the same
 * sequence as an AI flow, switched OFF: "My Email Flow emails".
 *
 * Nothing changes for anyone until they switch a flow on. The old sequence keeps sending
 * exactly as before; once a flow is on, new leads go into the flow and the people already
 * in the old sequence finish their follow-ups there (no gap, and nobody gets both).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('outreach_flows') || !Schema::hasTable('outreach_email_templates') || !Schema::hasTable('outreach_settings')) {
            return;
        }

        $now = now('Asia/Manila')->format('Y-m-d H:i:s');

        foreach (DB::table('outreach_settings')->where('delete_status', 'active')->get() as $settings) {
            $userId = (int) $settings->usersId;

            if ($userId <= 0 || DB::table('outreach_flows')->where('usersId', $userId)->exists()) {
                continue;
            }

            $templates = DB::table('outreach_email_templates')
                ->where('usersId', $userId)
                ->where('delete_status', 'active')
                ->where('isActive', true)
                ->orderBy('sendOrder')->orderBy('id')
                ->get(['id', 'name', 'waitDays'])
                ->map(function ($row) {
                    return ['id' => (int) $row->id, 'name' => (string) $row->name, 'waitDays' => max(1, (int) ($row->waitDays ?? 3))];
                })->all();

            if (empty($templates)) {
                continue;
            }

            $noReply = max(1, (int) ($settings->noReplyAfterDays ?? 14));

            DB::table('outreach_flows')->insert([
                'usersId' => $userId,
                'name' => 'My Email Flow emails',
                'status' => 'off',
                'graph' => json_encode(FlowStarters::fromSequence($templates, $noReply), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'aboutOffer' => null,
                'replyRule' => 'stop',
                'replyTarget' => null,
                'source' => 'sequence',
                'delete_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('outreach_flows')) {
            DB::table('outreach_flows')->where('source', 'sequence')->where('status', 'off')
                ->where('name', 'My Email Flow emails')->delete();
        }
    }
};
