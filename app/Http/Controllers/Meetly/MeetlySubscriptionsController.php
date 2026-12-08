<?php

namespace App\Http\Controllers\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyPayment;
use App\Services\Meetly\MeetlySettings;
use App\Services\Meetly\MeetlyTime;
use Illuminate\Http\Request;

/**
 * Meetly > Subscriptions: every paid plan by where it stands (as Meetly last
 * described the client): running, ending within 7 days, or lapsed in the
 * last 90 days, with each client's last payment and what a month of the
 * running plans is worth.
 */
class MeetlySubscriptionsController extends MeetlyController
{
    public const VIEWS = [
        'active' => 'Running',
        'expiring' => 'Ending in 7 days',
        'lapsed' => 'Lapsed (90 days)',
    ];

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return $this->notInstalled('Subscriptions');
        }

        $view = isset(self::VIEWS[(string) $request->query('view')]) ? (string) $request->query('view') : 'active';
        $plan = in_array((string) $request->query('plan'), MeetlySettings::PLAN_KEYS, true) ? (string) $request->query('plan') : '';
        $search = trim((string) $request->query('q', ''));
        $now = MeetlyTime::now();

        $scopes = [
            'active' => fn ($q) => $q->where(fn ($q) => $q->whereNull('planEndsAt')->orWhere('planEndsAt', '>', $now)),
            'expiring' => fn ($q) => $q->whereBetween('planEndsAt', [$now, $now->copy()->addDays(7)]),
            'lapsed' => fn ($q) => $q->where('planEndsAt', '<=', $now)->where('planEndsAt', '>', $now->copy()->subDays(90)),
        ];
        $base = fn () => MeetlyClient::active()->where('plan', '!=', 'free');

        $clients = $base()->where($scopes[$view])
            ->when($plan !== '', fn ($q) => $q->where('plan', $plan))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')
                ->orWhere('email', 'like', '%'.$search.'%')
                ->orWhere('ref', $search)))
            ->orderByRaw('CASE WHEN planEndsAt IS NULL THEN 1 ELSE 0 END')
            ->orderBy('planEndsAt', $view === 'lapsed' ? 'desc' : 'asc')
            ->paginate(30)->withQueryString();

        $lastPaid = MeetlyPayment::active()->where('status', MeetlyPayment::PAID)->whereIn('ref', $clients->pluck('ref'))
            ->orderByDesc('paidAt')->get()->unique('ref')->keyBy('ref');

        $plans = MeetlySettings::plans();
        $running = $base()->where($scopes['active'])->selectRaw('plan, COUNT(*) as n')->groupBy('plan')->pluck('n', 'plan')->map(fn ($n) => (int) $n);
        $monthly = $running->reduce(fn (float $sum, int $n, string $key) => $sum + $n * (float) ($plans[$key]['price'] ?? 0), 0.0);

        return view('meetly.subscriptions', [
            'clients' => $clients,
            'lastPaid' => $lastPaid,
            'plans' => $plans,
            'counts' => collect($scopes)->map(fn ($scope) => $base()->where($scope)->count())->all(),
            'running' => $running->all(),
            'monthly' => $monthly,
            'filters' => compact('view', 'plan', 'search'),
        ]);
    }
}
