<?php

namespace App\Modules\OutreachEngine\Services\Flows;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;

/**
 * Simple numbers for a flow: per step (how many leads passed, how many are there now,
 * emails sent and opened, replies that came in there, waiting for approval, branch counts)
 * and for the whole flow.
 *
 * The per-step part is in the shared builder's stats shape:
 *   { stepId: { text: "12 passed · 3 here", branches: { branchKey: 5 } } }
 */
class FlowStats
{
    public static function forFlow(OutreachFlow $flow, FlowGraph $graph): array
    {
        $flowId = (int) $flow->id;

        $passed = OutreachFlowEvent::query()->where('flowId', $flowId)
            ->whereIn('type', [OutreachFlowEvent::TYPE_STEP, OutreachFlowEvent::TYPE_ENTER])
            ->whereNotNull('nodeId')
            ->groupBy('nodeId')
            ->selectRaw('nodeId, COUNT(DISTINCT runId) as n')
            ->pluck('n', 'nodeId');

        $here = OutreachFlowRun::query()->where('flowId', $flowId)->active()->live()
            ->groupBy('currentNodeId')
            ->selectRaw('currentNodeId, COUNT(*) as n')
            ->pluck('n', 'currentNodeId');

        $sent = OutreachEmailLog::query()->where('flowId', $flowId)->active()
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])
            ->groupBy('flowNodeId')
            ->selectRaw('flowNodeId, COUNT(*) as n')
            ->pluck('n', 'flowNodeId');

        // Emails whose open tracker picture was loaded (OpenTracker): a rough sign.
        $opened = OutreachEmailLog::query()->where('flowId', $flowId)->active()
            ->where('status', OutreachEmailLog::STATUS_SENT)->whereNotNull('openedAt')
            ->groupBy('flowNodeId')
            ->selectRaw('flowNodeId, COUNT(*) as n')
            ->pluck('n', 'flowNodeId');

        // The replies that came in while the lead was at the step (the reply event keeps the
        // message; "They replied while at ..., went to ..." is a second event without it). At a
        // "Wait for a reply" step they are its "Replied" path, so no chip there.
        $replies = OutreachFlowEvent::query()->where('flowId', $flowId)->active()
            ->where('type', OutreachFlowEvent::TYPE_REPLY)->whereNotNull('inboundId')->whereNotNull('nodeId')
            ->groupBy('nodeId')
            ->selectRaw('nodeId, COUNT(*) as n')
            ->pluck('n', 'nodeId');

        $approval = OutreachFlowDraft::query()->where('flowId', $flowId)->active()
            ->where('status', OutreachFlowDraft::STATUS_APPROVAL)
            ->groupBy('nodeId')
            ->selectRaw('nodeId, COUNT(*) as n')
            ->pluck('n', 'nodeId');

        $branchRows = OutreachFlowEvent::query()->where('flowId', $flowId)
            ->where('type', OutreachFlowEvent::TYPE_BRANCH)
            ->groupBy('nodeId', 'branch')
            ->selectRaw('nodeId, branch, COUNT(*) as n')
            ->get();

        $branches = [];
        foreach ($branchRows as $row) {
            $branches[(string) $row->nodeId][(string) $row->branch] = (int) $row->n;
        }

        $nodes = [];

        foreach ($graph->nodes() as $id => $node) {
            $p = (int) ($passed[$id] ?? 0);
            $h = (int) ($here[$id] ?? 0);
            $parts = [];

            switch ($node['kind']) {
                case 'start':
                    $parts[] = $p . ' let in';
                    break;
                case 'send':
                case 'ai_reply':
                    $parts[] = (int) ($sent[$id] ?? 0) . ' sent';
                    if ((int) ($opened[$id] ?? 0) > 0) {
                        $parts[] = (int) $opened[$id] . ' opened';
                    }
                    if ((int) ($replies[$id] ?? 0) > 0) {
                        $parts[] = (int) $replies[$id] . ' replied';
                    }
                    if ((int) ($approval[$id] ?? 0) > 0) {
                        $parts[] = (int) $approval[$id] . ' to approve';
                    }
                    if ($h > 0) {
                        $parts[] = $h . ' here';
                    }
                    break;
                case 'end':
                    $parts[] = $p . ' ended here';
                    break;
                case 'handoff':
                    $parts[] = $p . ' handed to you';
                    break;
                default:
                    $parts[] = $p . ' passed';
                    if ($node['kind'] !== 'wait_reply' && (int) ($replies[$id] ?? 0) > 0) {
                        $parts[] = (int) $replies[$id] . ' replied';
                    }
                    if ($h > 0) {
                        $parts[] = $h . ' here';
                    }
            }

            $nodes[$id] = [
                'text' => implode(' · ', $parts),
                'branches' => $branches[$id] ?? (object) [],
            ];
        }

        $runs = OutreachFlowRun::query()->where('flowId', $flowId)->active();

        $replied = OutreachFlowEvent::query()->where('flowId', $flowId)->where('type', OutreachFlowEvent::TYPE_REPLY)
            ->distinct()->count('runId');

        return [
            'nodes' => $nodes,
            'totals' => [
                'inFlow' => (clone $runs)->live()->count(),
                'approval' => (int) OutreachFlowDraft::query()->where('flowId', $flowId)->active()->where('status', OutreachFlowDraft::STATUS_APPROVAL)->count(),
                'needsYou' => (clone $runs)->where('status', OutreachFlowRun::STATUS_NEEDS_YOU)->count(),
                'finished' => (clone $runs)->whereIn('status', [OutreachFlowRun::STATUS_DONE, OutreachFlowRun::STATUS_STOPPED])->count(),
                'entered' => (clone $runs)->count(),
                'sent' => (int) array_sum($sent->all()),
                'opened' => (int) array_sum($opened->all()),
                'replied' => (int) $replied,
            ],
        ];
    }
}
