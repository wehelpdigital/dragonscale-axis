<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinCampaign;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinPost;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use Carbon\Carbon;
use App\Services\Linkedin\Flows\LinkedinFlows;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * The numbers on LinkedIn > Dashboard: activity per day (from
 * linkedin_activity), the outreach funnel per people flow (campaigns moved
 * into flows on 2026-12-15), and post engagement.
 * Days are Philippine days.
 */
class LinkedinReports
{
    /** The series drawn on the activity chart, and the activity types each counts. */
    public const SERIES = [
        'invites' => ['Connect requests', ['invite_sent']],
        'accepted' => ['Accepted', ['invite_accepted']],
        'messages' => ['Messages', ['message_sent', 'followup_sent', 'comment_dm_sent']],
        'replies' => ['Replies', ['reply_received']],
        'comments' => ['Comments answered', ['comment_replied']],
        'engaged' => ['Comments on people\'s posts', ['post_commented']],
    ];

    /** @return array{0: Carbon, 1: Carbon} */
    public static function range(?string $from, ?string $to): array
    {
        $now = LinkedinSetting::now();
        try {
            $end = $to ? Carbon::parse($to, LinkedinSetting::TZ)->endOfDay() : $now->copy()->endOfDay();
        } catch (\Throwable $e) {
            $end = $now->copy()->endOfDay();
        }
        try {
            $start = $from ? Carbon::parse($from, LinkedinSetting::TZ)->startOfDay() : $end->copy()->subDays(29)->startOfDay();
        } catch (\Throwable $e) {
            $start = $end->copy()->subDays(29)->startOfDay();
        }
        if ($start->gt($end)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }
        if ($start->lt($end->copy()->subDays(730))) {
            $start = $end->copy()->subDays(730)->startOfDay();
        }

        return [$start, $end];
    }

    public function summary(int $userId, Carbon $start, Carbon $end, string $group = 'day'): array
    {
        return [
            'kpis' => $this->kpis($userId, $start, $end),
            'trend' => $this->trend($userId, $start, $end, in_array($group, ['day', 'week', 'month'], true) ? $group : 'day'),
            'funnel' => $this->funnel($userId),
            'posts' => $this->posts($userId, $start, $end),
            'recent' => $this->recent($userId),
        ];
    }

    private function kpis(int $userId, Carbon $start, Carbon $end): array
    {
        $counts = LinkedinActivity::active()->forUser($userId)->whereBetween('occurredAt', [$start, $end])
            ->select('type', DB::raw('COUNT(*) as n'))->groupBy('type')->pluck('n', 'type')->map(fn ($n) => (int) $n);
        $sum = fn (array $types) => array_sum(array_map(fn ($t) => $counts[$t] ?? 0, $types));

        $prospects = LinkedinProspect::active()->forUser($userId);
        $invited = (clone $prospects)->whereBetween('invitedAt', [$start, $end]);
        $invitedCount = (clone $invited)->count();
        $acceptedOfThose = (clone $invited)->whereNotNull('connectedAt')->count();
        $messaged = (clone $prospects)->whereBetween('messagedAt', [$start, $end]);
        $messagedCount = (clone $messaged)->count();
        $repliedOfThose = (clone $messaged)->whereNotNull('repliedAt')->count();
        $posts = LinkedinPost::active()->forUser($userId)->where('status', 'published')->whereBetween('publishedAt', [$start, $end]);

        return [
            'invites' => $sum(['invite_sent']),
            'accepted' => $sum(['invite_accepted']),
            'acceptRate' => $invitedCount > 0 ? round($acceptedOfThose / $invitedCount * 100, 1) : null,
            'messages' => $sum(['message_sent', 'followup_sent', 'comment_dm_sent']),
            'replies' => $sum(['reply_received']),
            'replyRate' => $messagedCount > 0 ? round($repliedOfThose / $messagedCount * 100, 1) : null,
            'pending' => (clone $prospects)->where('status', 'invited')->count(),
            'waiting' => (clone $prospects)->where('status', 'new')->count(),
            'posts' => (clone $posts)->count(),
            'reactions' => (int) (clone $posts)->sum('reactionsCount'),
            'commentsFound' => $sum(['comment_found']),
            'commentsReplied' => $sum(['comment_replied']),
            'engaged' => $sum(['post_commented']),
        ];
    }

    private function trend(int $userId, Carbon $start, Carbon $end, string $group): array
    {
        $rows = LinkedinActivity::active()->forUser($userId)->whereBetween('occurredAt', [$start, $end])
            ->select(DB::raw('DATE(occurredAt) as d'), 'type', DB::raw('COUNT(*) as n'))->groupBy('d', 'type')->get();

        $bucket = fn (Carbon $day) => match ($group) {
            'week' => $day->copy()->startOfWeek()->format('Y-m-d'),
            'month' => $day->format('Y-m'),
            default => $day->format('Y-m-d'),
        };
        $label = fn (string $key) => match ($group) {
            'week' => 'Week of ' . Carbon::parse($key)->format('M j'),
            'month' => Carbon::parse($key . '-01')->format('M Y'),
            default => Carbon::parse($key)->format('M j'),
        };

        $keys = [];
        foreach (CarbonPeriod::create($start->copy()->startOfDay(), '1 day', $end->copy()->startOfDay()) as $day) {
            $keys[$bucket(Carbon::instance($day))] = true;
        }
        $keys = array_keys($keys);
        $series = [];
        foreach (self::SERIES as $name => [$title]) {
            $series[$name] = array_fill_keys($keys, 0);
        }
        foreach ($rows as $row) {
            $key = $bucket(Carbon::parse($row->d));
            foreach (self::SERIES as $name => [, $types]) {
                if (in_array($row->type, $types, true) && isset($series[$name][$key])) {
                    $series[$name][$key] += (int) $row->n;
                }
            }
        }

        return [
            'labels' => array_map($label, $keys),
            'series' => collect(self::SERIES)->map(fn ($def, $name) => ['key' => $name, 'name' => $def[0], 'data' => array_values($series[$name])])->values()->all(),
        ];
    }

    /**
     * Per people flow (on first, then the newest; at most 12): found by its search (or went
     * in, for a flow without one), invited, accepted, messaged and replied, from its runs.
     */
    private function funnel(int $userId): array
    {
        if (! LinkedinFlows::installed()) {
            return $this->campaignFunnel($userId);
        }
        $flows = LinkedinFlow::active()->forUser($userId)->people()->orderByDesc('status')->orderByDesc('id')->limit(12)->get();
        $runs = LinkedinFlowRun::where('usersId', $userId)->whereIn('flowId', $flows->pluck('id'))
            ->select('flowId',
                DB::raw('COUNT(*) as went'),
                DB::raw('SUM(CASE WHEN invitedAt IS NOT NULL THEN 1 ELSE 0 END) as invited'),
                DB::raw('SUM(CASE WHEN connectedAt IS NOT NULL AND invitedAt IS NOT NULL THEN 1 ELSE 0 END) as connected'),
                DB::raw('SUM(CASE WHEN sentCount > 0 THEN 1 ELSE 0 END) as messaged'),
                DB::raw('SUM(CASE WHEN replyAt IS NOT NULL THEN 1 ELSE 0 END) as replied'))
            ->groupBy('flowId')->get()->keyBy('flowId');
        $searches = LinkedinCampaign::where('usersId', $userId)->whereIn('flowId', $flows->pluck('id'))->pluck('id', 'flowId');
        $found = LinkedinProspect::active()->forUser($userId)->whereIn('campaignId', $searches->values())
            ->groupBy('campaignId')->selectRaw('campaignId, COUNT(*) as n')->pluck('n', 'campaignId');

        return $flows->map(function (LinkedinFlow $f) use ($runs, $searches, $found) {
            $r = $runs[$f->id] ?? null;
            $search = $searches[$f->id] ?? null;

            return [
                'id' => (int) $f->id,
                'name' => (string) $f->name,
                'status' => $f->isOn() ? 'on' : 'off',
                'statusLabel' => $f->isOn() ? 'On' : 'Off',
                'statusBadge' => $f->isOn() ? 'bg-success' : 'bg-light text-dark',
                'url' => route('linkedin-flows.edit', ['id' => $f->id]),
                'foundLabel' => $search ? 'Found' : 'Went in',
                'found' => $search ? (int) ($found[$search] ?? 0) : (int) ($r->went ?? 0),
                'invited' => (int) ($r->invited ?? 0),
                'connected' => (int) ($r->connected ?? 0),
                'messaged' => (int) ($r->messaged ?? 0),
                'replied' => (int) ($r->replied ?? 0),
            ];
        })->values()->all();
    }

    /** Before the flow tables: the funnel per campaign. */
    private function campaignFunnel(int $userId): array
    {
        $campaigns = LinkedinCampaign::active()->forUser($userId)->orderByDesc('id')->limit(12)->get();
        $stats = LinkedinProspect::active()->forUser($userId)->whereIn('campaignId', $campaigns->pluck('id'))
            ->select('campaignId',
                DB::raw('COUNT(*) as found'),
                DB::raw('SUM(CASE WHEN invitedAt IS NOT NULL THEN 1 ELSE 0 END) as invited'),
                DB::raw('SUM(CASE WHEN connectedAt IS NOT NULL AND invitedAt IS NOT NULL THEN 1 ELSE 0 END) as connected'),
                DB::raw('SUM(CASE WHEN messagedAt IS NOT NULL THEN 1 ELSE 0 END) as messaged'),
                DB::raw('SUM(CASE WHEN repliedAt IS NOT NULL THEN 1 ELSE 0 END) as replied'))
            ->groupBy('campaignId')->get()->keyBy('campaignId');

        return $campaigns->map(function (LinkedinCampaign $c) use ($stats) {
            $s = $stats[$c->id] ?? null;

            return [
                'id' => $c->id,
                'name' => $c->name,
                'status' => $c->status,
                'statusLabel' => LinkedinCampaign::STATUSES[$c->status] ?? $c->status,
                'statusBadge' => LinkedinCampaign::STATUS_BADGES[$c->status] ?? 'bg-secondary',
                'found' => (int) ($s->found ?? 0),
                'invited' => (int) ($s->invited ?? 0),
                'connected' => (int) ($s->connected ?? 0),
                'messaged' => (int) ($s->messaged ?? 0),
                'replied' => (int) ($s->replied ?? 0),
            ];
        })->values()->all();
    }

    private function posts(int $userId, Carbon $start, Carbon $end): array
    {
        return LinkedinPost::active()->forUser($userId)->where('status', 'published')->whereBetween('publishedAt', [$start, $end])
            ->orderByDesc('publishedAt')->limit(12)->get()->reverse()->map(fn (LinkedinPost $p) => [
                'id' => $p->id,
                'label' => $p->publishedAt ? $p->publishedAt->format('M j') : '',
                'excerpt' => $p->excerpt(70),
                'reactions' => (int) $p->reactionsCount,
                'comments' => (int) $p->commentsCount,
                'reposts' => (int) $p->repostsCount,
                'impressions' => $p->impressionsCount,
                'url' => $p->linkedinUrl(),
            ])->values()->all();
    }

    private function recent(int $userId): array
    {
        return LinkedinActivity::active()->forUser($userId)->orderByDesc('occurredAt')->orderByDesc('id')->limit(25)->get()
            ->map(fn (LinkedinActivity $a) => [
                'type' => $a->type,
                'icon' => LinkedinActivity::ICONS[$a->type] ?? 'bx-radio-circle',
                'label' => LinkedinActivity::TYPES[$a->type] ?? $a->type,
                'summary' => $a->summary,
                'at' => $a->occurredAt ? $a->occurredAt->format('M j, g:i A') : '',
            ])->values()->all();
    }
}
