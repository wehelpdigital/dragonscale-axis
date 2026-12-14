<?php

namespace App\Http\Controllers\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinProspect;
use App\Services\Linkedin\Flows\LinkedinFlowEngine;
use App\Services\Linkedin\Flows\LinkedinFlows;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Yajra\DataTables\Facades\DataTables;

/**
 * LinkedIn > Prospects: everyone the flows' LinkedIn searches (and, before 2026-12-15, the
 * campaigns) found, and where each one is. Filter by flow: the people its search found and
 * the people it took in from elsewhere.
 */
class LinkedinProspectsController extends LinkedinController
{
    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Prospects');
        }
        $uid = $this->userId();

        return view('linkedin.prospects', [
            'flows' => LinkedinFlows::installed() ? LinkedinFlow::active()->forUser($uid)->people()->orderByDesc('id')->get(['id', 'name']) : collect(),
            // searches no flow owns (campaigns deleted before the move, kept with their people)
            'campaigns' => LinkedinCampaign::active()->forUser($uid)->when(LinkedinFlows::installed(), fn ($q) => $q->whereNull('flowId'))->orderByDesc('id')->get(['id', 'name']),
            'statuses' => LinkedinProspect::STATUSES,
        ]);
    }

    private function filtered(Request $request)
    {
        $uid = $this->userId();
        $query = LinkedinProspect::active()->forUser($uid);
        if ($request->filled('flowId') && LinkedinFlows::installed()) {
            $flowId = (int) $request->input('flowId');
            $query->where(fn ($w) => $w
                ->whereIn('campaignId', LinkedinCampaign::where('usersId', $uid)->where('flowId', $flowId)->select('id'))
                ->orWhereIn('id', LinkedinFlowRun::where('usersId', $uid)->where('flowId', $flowId)->whereNotNull('prospectId')->select('prospectId')));
        }
        if ($request->filled('campaignId')) {
            $query->where('campaignId', (int) $request->input('campaignId'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('q')) {
            $q = '%' . str_replace(['%', '_'], ['\%', '\_'], trim((string) $request->input('q'))) . '%';
            $query->where(fn ($w) => $w->where('fullName', 'like', $q)->orWhere('headline', 'like', $q)->orWhere('companyName', 'like', $q)->orWhere('location', 'like', $q));
        }

        return $query;
    }

    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The LinkedIn tables are not installed yet.', 503);
        }
        $campaigns = LinkedinCampaign::forUser($this->userId())->pluck('name', 'id');
        $flowOf = $this->flowNames();
        $when = fn ($d) => $d ? $d->format('M j, g:i A') : null;

        return DataTables::of($this->filtered($request))
            ->addColumn('name', fn (LinkedinProspect $p) => $p->displayName())
            ->addColumn('url', fn (LinkedinProspect $p) => $p->linkedinUrl())
            ->addColumn('campaign', fn (LinkedinProspect $p) => $flowOf($p) ?? $campaigns[$p->campaignId] ?? '—')
            ->addColumn('statusLabel', fn (LinkedinProspect $p) => LinkedinProspect::STATUSES[$p->status] ?? $p->status)
            ->addColumn('statusBadge', fn (LinkedinProspect $p) => LinkedinProspect::STATUS_BADGES[$p->status] ?? 'bg-secondary')
            ->addColumn('distanceLabel', fn (LinkedinProspect $p) => LinkedinProspect::DISTANCES[$p->networkDistance] ?? null)
            ->addColumn('invited', fn (LinkedinProspect $p) => $when($p->invitedAt))
            ->addColumn('connected', fn (LinkedinProspect $p) => $when($p->connectedAt))
            ->addColumn('messaged', fn (LinkedinProspect $p) => $when($p->messagedAt))
            ->addColumn('replied', fn (LinkedinProspect $p) => $when($p->repliedAt))
            ->addColumn('found', fn (LinkedinProspect $p) => $when($p->created_at))
            ->escapeColumns([])
            ->make(true);
    }

    /** One person in full (the side panel). */
    public function show(Request $request)
    {
        $p = LinkedinProspect::active()->forUser($this->userId())->find((int) $request->query('id'));
        if (! $p) {
            return $this->fail('Not found.', 404);
        }
        $when = fn ($d) => $d ? $d->format('M j, Y g:i A') : null;

        return $this->json(array_merge($p->only(['id', 'status', 'statusNote', 'headline', 'companyName', 'location', 'inviteNote', 'welcomeDraft', 'messageText', 'replyText', 'lastError', 'attempts']), [
            'name' => $p->displayName(),
            'url' => $p->linkedinUrl(),
            'campaign' => ($this->flowNames())($p) ?? optional(LinkedinCampaign::find($p->campaignId))->name,
            'statusLabel' => LinkedinProspect::STATUSES[$p->status] ?? $p->status,
            'statusBadge' => LinkedinProspect::STATUS_BADGES[$p->status] ?? 'bg-secondary',
            'distanceLabel' => LinkedinProspect::DISTANCES[$p->networkDistance] ?? null,
            'timeline' => array_values(array_filter([
                ['Found', $when($p->created_at)],
                ['Connect request sent', $when($p->invitedAt)],
                ['Connected', $when($p->connectedAt)],
                ['Message sent', $when($p->messagedAt)],
                [$p->status === 'messaged' ? 'Follow-up not sent (given up)' : 'Follow-up sent', $when($p->followedUpAt)],
                ['Replied', $when($p->repliedAt)],
            ], fn ($row) => $row[1] !== null)),
        ]));
    }

    /** skip | requeue | replied (marked by hand) | delete */
    public function action(Request $request)
    {
        $ids = array_filter(array_map('intval', (array) $request->input('ids', [$request->input('id')])));
        $action = (string) $request->input('action');
        if ($ids === [] || ! in_array($action, ['skip', 'requeue', 'replied', 'delete'], true)) {
            return $this->fail('Choose who and what to do.');
        }
        $rows = LinkedinProspect::active()->forUser($this->userId())->whereIn('id', $ids)->get();
        $done = 0;
        foreach ($rows as $p) {
            if ($action === 'skip' && in_array($p->status, ['new', 'connected', 'failed'], true)) {
                $p->update(['status' => 'skipped', 'statusNote' => 'Skipped by you', 'lockedUntil' => null]);
                // Skipped here: their flow stops for them too (nothing more is sent).
                $run = $p->flowRunId && LinkedinFlows::installed() ? LinkedinFlowRun::where('usersId', $this->userId())->live()->find($p->flowRunId) : null;
                $run && (new LinkedinFlowEngine($this->settings()))->finish($run, 'stopped', 'Skipped by you in Prospects.');
                $done++;
            } elseif ($action === 'requeue' && in_array($p->status, ['skipped', 'failed'], true)) {
                // Back to where they were: connected people get the message, the rest wait for a connect request.
                $p->update(['status' => $p->connectedAt ? 'connected' : ($p->invitedAt ? 'invited' : 'new'), 'statusNote' => null, 'attempts' => 0, 'lastError' => null, 'lockedUntil' => null]);
                $done++;
            } elseif ($action === 'replied' && in_array($p->status, ['connected', 'messaged', 'followed_up'], true)) {
                $p->update(['status' => 'replied', 'repliedAt' => \App\Models\LinkedinSetting::now(), 'statusNote' => 'Marked as replied by you']);
                $done++;
            } elseif ($action === 'delete' && in_array($p->status, ['new', 'skipped', 'failed'], true)) {
                $p->update(['delete_status' => 'deleted']);
                $done++;
            }
        }

        return $done > 0 ? $this->json(['done' => $done], $done . ' updated.') : $this->fail('Nothing could be changed for the chosen people.');
    }

    /**
     * The flow a prospect belongs to, by name: the flow they are (or were) in, else the flow
     * whose search found them; null when neither (an old campaign's person).
     */
    private function flowNames(): \Closure
    {
        if (! LinkedinFlows::installed()) {
            return fn () => null;
        }
        $uid = $this->userId();
        $names = LinkedinFlow::forUser($uid)->pluck('name', 'id');
        $bySearch = LinkedinCampaign::forUser($uid)->whereNotNull('flowId')->pluck('flowId', 'id');
        $runs = [];

        return function (LinkedinProspect $p) use ($names, $bySearch, &$runs, $uid) {
            if ($p->flowRunId) {
                $runs[$p->flowRunId] ??= LinkedinFlowRun::where('usersId', $uid)->whereKey($p->flowRunId)->value('flowId');
                if ($runs[$p->flowRunId] && isset($names[$runs[$p->flowRunId]])) {
                    return 'Flow: ' . $names[$runs[$p->flowRunId]];
                }
            }
            $flowId = $bySearch[$p->campaignId] ?? null;

            return $flowId && isset($names[$flowId]) ? 'Flow: ' . $names[$flowId] : null;
        };
    }

    public function export(Request $request): StreamedResponse
    {
        $campaigns = LinkedinCampaign::forUser($this->userId())->pluck('name', 'id');
        $flowOf = $this->flowNames();
        $query = $this->filtered($request)->orderBy('id');

        return response()->streamDownload(function () use ($query, $campaigns, $flowOf) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Name', 'Headline', 'Company', 'Location', 'LinkedIn', 'Flow / campaign', 'Status', 'Note', 'Invited', 'Connected', 'Messaged', 'Replied', 'Reply']);
            $query->chunk(500, function ($rows) use ($out, $campaigns, $flowOf) {
                foreach ($rows as $p) {
                    fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, [
                        $p->displayName(), $p->headline, $p->companyName, $p->location, $p->linkedinUrl(), $flowOf($p) ?? $campaigns[$p->campaignId] ?? '',
                        LinkedinProspect::STATUSES[$p->status] ?? $p->status, $p->statusNote,
                        optional($p->invitedAt)->format('Y-m-d H:i'), optional($p->connectedAt)->format('Y-m-d H:i'),
                        optional($p->messagedAt)->format('Y-m-d H:i'), optional($p->repliedAt)->format('Y-m-d H:i'), $p->replyText,
                    ]));
                }
            });
            fclose($out);
        }, 'linkedin-prospects-' . now()->format('Ymd-His') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
