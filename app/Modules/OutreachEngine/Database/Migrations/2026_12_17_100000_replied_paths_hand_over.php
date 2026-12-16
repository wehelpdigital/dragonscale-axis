<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder flows: "they replied" paths end with "Hand over to me".
 *
 * The starter flows (and the email sequences imported on 2026-12-14) ended a reply path
 * with an End step called "Replied (in your Inbox)" or "Handed to you". An End step only
 * stops the flow: it never opened an Inbox conversation, so those replies were not in the
 * Inbox. Each such End step becomes a "Hand over to me" step with the same id (so "Go to"
 * steps and the reports still find it). When a "Mark" step just before it already notifies
 * you, the new step does not notify again.
 *
 * Leads whose reply was swallowed that way (they wrote back, no flow is talking to them,
 * and there is no conversation for that mailbox) get one now.
 */
return new class extends Migration
{
    private const OUTCOMES = [
        'Replied (in your Inbox)' => 'They replied',
        'Handed to you' => '',
    ];

    public function up(): void
    {
        $this->convertFlows();
        $this->backfillConversations();
    }

    protected function convertFlows(): void
    {
        if (!Schema::hasTable('outreach_flows')) {
            return;
        }

        try {
            $changed = 0;

            DB::table('outreach_flows')->where('delete_status', 'active')->orderBy('id')
                ->select(['id', 'graph'])->chunkById(100, function ($flows) use (&$changed) {
                    foreach ($flows as $flow) {
                        $graph = json_decode((string) $flow->graph, true);

                        if (!is_array($graph) || !is_array($graph['steps'] ?? null)) {
                            continue;
                        }

                        $count = 0;
                        $graph['steps'] = $this->lane($graph['steps'], $count);

                        if ($count > 0) {
                            DB::table('outreach_flows')->where('id', $flow->id)->update([
                                'graph' => json_encode($graph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            ]);
                            $changed++;
                        }
                    }
                });

            if ($changed > 0) {
                Log::info('[OutreachEngine] ' . $changed . ' flow(s): "replied" End steps are now "Hand over to me".');
            }
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Replied End steps not converted: ' . $e->getMessage());
        }
    }

    /** One lane: its last step converted when it is a "replied" End, then every branch inside it. */
    protected function lane(array $steps, int &$count): array
    {
        foreach ($steps as $i => $step) {
            if (!is_array($step)) {
                continue;
            }

            foreach ((array) ($step['branches'] ?? []) as $b => $branch) {
                if (is_array($branch) && is_array($branch['steps'] ?? null)) {
                    $steps[$i]['branches'][$b]['steps'] = $this->lane($branch['steps'], $count);
                }
            }
        }

        $last = count($steps) - 1;
        $end = $steps[$last] ?? null;

        if (!is_array($end) || ($end['kind'] ?? '') !== 'end') {
            return $steps;
        }

        $outcome = trim((string) ($end['data']['outcome'] ?? ''));

        if (!array_key_exists($outcome, self::OUTCOMES)) {
            return $steps;
        }

        $before = $steps[$last - 1] ?? null;
        $marked = is_array($before) && ($before['kind'] ?? '') === 'mark' && !empty($before['data']['notify']);

        $steps[$last] = [
            'id' => $end['id'] ?? null,
            'kind' => 'handoff',
            'data' => [
                'note' => self::OUTCOMES[$outcome],
                'notify' => !$marked,
                'emailMe' => false,
                'interest' => '',
            ],
        ];
        $count++;

        return $steps;
    }

    protected function backfillConversations(): void
    {
        foreach (['outreach_inbound_messages', 'outreach_leads', 'outreach_conversations', 'outreach_flow_runs'] as $table) {
            if (!Schema::hasTable($table)) {
                return;
            }
        }

        if (!Schema::hasColumn('outreach_inbound_messages', 'mailbox')) {
            return;
        }

        try {
            $live = DB::table('outreach_flow_runs')->whereNotNull('activeLeadId')->pluck('activeLeadId')->map(function ($id) {
                return (int) $id;
            })->flip()->all();

            $rows = DB::table('outreach_inbound_messages')
                ->where('delete_status', 'active')
                ->whereNotNull('leadId')
                ->where('direction', 'inbound')
                ->where('isBounce', false)
                ->groupBy('usersId', 'leadId', 'mailbox')
                ->selectRaw('usersId, leadId, mailbox, MAX(companyId) as companyId, MIN(COALESCE(receivedAt, created_at)) as firstAt, MAX(COALESCE(receivedAt, created_at)) as lastAt,'
                    . ' SUM(CASE WHEN readAt IS NULL THEN 1 ELSE 0 END) as unread, SUM(CASE WHEN isReplied = 0 THEN 1 ELSE 0 END) as unanswered')
                ->get();

            $now = Carbon::now('Asia/Manila')->format('Y-m-d H:i:s');
            $made = 0;

            foreach ($rows as $row) {
                $mailbox = (string) ($row->mailbox ?: 'main');

                if (isset($live[(int) $row->leadId])) {
                    continue;
                }

                $has = DB::table('outreach_conversations')->where('usersId', $row->usersId)->where('leadId', $row->leadId)
                    ->where('mailbox', $mailbox)->where('delete_status', 'active')->exists();

                if ($has || !DB::table('outreach_leads')->where('id', $row->leadId)->where('delete_status', 'active')->exists()) {
                    continue;
                }

                $open = (int) $row->unread > 0 || (int) $row->unanswered > 0;

                DB::table('outreach_conversations')->insert([
                    'usersId' => (int) $row->usersId,
                    'leadId' => (int) $row->leadId,
                    'companyId' => $row->companyId ? (int) $row->companyId : null,
                    'mailbox' => $mailbox,
                    'status' => $open ? 'open' : 'done',
                    'source' => 'reply',
                    'handedAt' => $row->firstAt,
                    'lastMessageAt' => $row->lastAt,
                    'doneAt' => $open ? null : $now,
                    'delete_status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $made++;
            }

            if ($made > 0) {
                Log::info('[OutreachEngine] Inbox: ' . $made . ' conversation(s) made for replies an End step had stopped.');
            }
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Inbox backfill (replied End steps) skipped: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
        // Nothing to undo: "Hand over to me" works on its own, and the conversations are real replies.
    }
};
