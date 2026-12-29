<?php

namespace App\Http\Controllers\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyEvent;
use App\Models\MeetlyPayment;
use App\Models\MeetlySupportTicket;
use App\Services\Meetly\MeetlyApp;
use App\Services\Meetly\MeetlySettings;
use App\Services\Meetly\MeetlyTime;
use Illuminate\Support\Facades\DB;

/**
 * Meetly > Dashboard: paying clients by plan (retired plans only while someone
 * still holds one), an MRR estimate (paying clients × the plan's monthly list
 * price), revenue this month (paid payments), webinar time sold this month,
 * payments waiting for a person, new sign-ups, and the link to Meetly (its
 * health, asked by the page, and the last event delivery).
 */
class MeetlyDashboardController extends MeetlyController
{
    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Dashboard');
        }

        $now = MeetlyTime::now();
        $plans = MeetlySettings::plans();
        $byPlan = MeetlyClient::active()->paying()->where('status', MeetlyClient::ACTIVE)
            ->selectRaw('plan, COUNT(*) as n')->groupBy('plan')->pluck('n', 'plan')->map(fn ($n) => (int) $n)->all();

        $paying = [];
        $mrr = 0.0;
        foreach ($plans as $key => $plan) {
            $n = (int) ($byPlan[$key] ?? 0);
            if ($key === 'free' || (! $plan['active'] && $n === 0)) {
                continue;
            }
            $paying[$key] = ['name' => $plan['name'], 'count' => $n, 'price' => (float) $plan['price'], 'mrr' => $n * (float) $plan['price']];
            $mrr += $n * (float) $plan['price'];
        }
        $otherPaying = array_sum(array_diff_key($byPlan, $plans));

        $paid = MeetlyPayment::active()->real()->where('status', MeetlyPayment::PAID);
        $webinarMonth = (clone $paid)->where('itemType', 'hours')->where('paidAt', '>=', $now->copy()->startOfMonth());
        $lastEvent = MeetlyEvent::active()->orderByDesc('id')->first();
        $lastDelivered = MeetlyEvent::active()->where('status', MeetlyEvent::DELIVERED)->orderByDesc('deliveredAt')->first();

        return view('meetly.dashboard', [
            'paying' => $paying,
            'otherPaying' => $otherPaying,
            'payingTotal' => array_sum($byPlan),
            'mrr' => $mrr,
            'revenueMonth' => (float) (clone $paid)->where('paidAt', '>=', $now->copy()->startOfMonth())->sum(DB::raw(MeetlyPayment::PESOS)),
            'paidMonth' => (clone $paid)->where('paidAt', '>=', $now->copy()->startOfMonth())->count(),
            'revenueAll' => (float) (clone $paid)->sum(DB::raw(MeetlyPayment::PESOS)),
            'webinarHoursMonth' => (int) (clone $webinarMonth)->sum('hours'),
            'webinarRevenueMonth' => (float) (clone $webinarMonth)->sum(DB::raw(MeetlyPayment::PESOS)),
            'reviews' => MeetlyPayment::active()->where('status', MeetlyPayment::REVIEW)->count(),
            'pending' => MeetlyPayment::active()->where('status', MeetlyPayment::PENDING)->count(),
            'clients' => MeetlyClient::active()->count(),
            'suspended' => MeetlyClient::active()->where('status', MeetlyClient::SUSPENDED)->count(),
            'signups7' => MeetlyClient::active()->where('registeredAt', '>=', $now->copy()->subDays(7))->count(),
            'signupsMonth' => MeetlyClient::active()->where('registeredAt', '>=', $now->copy()->startOfMonth())->count(),
            'openTickets' => MeetlySupportTicket::active()->where('status', MeetlySupportTicket::OPEN)->count(),
            'recent' => MeetlyPayment::active()->orderByRaw("CASE WHEN status = 'review' THEN 0 ELSE 1 END")->orderByDesc('id')->limit(8)->get(),
            'linked' => app(MeetlyApp::class)->configured(),
            'appUrl' => (string) config('meetly.app_url', ''),
            'lastHealth' => MeetlyApp::lastHealth(),
            'lastEvent' => $lastEvent,
            'lastDelivered' => $lastDelivered,
            'eventsWaiting' => MeetlyEvent::active()->where('status', MeetlyEvent::PENDING)->count(),
            'eventsFailed' => MeetlyEvent::active()->where('status', MeetlyEvent::FAILED)->count(),
        ]);
    }
}
