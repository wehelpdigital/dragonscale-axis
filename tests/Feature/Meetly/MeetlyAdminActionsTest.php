<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyEvent;
use App\Models\MeetlyPayment;
use App\Services\Meetly\MeetlyCallbacks;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * What a person does in Meetly > Payments and on a client's page: approve or
 * reject a payment (a signed payment.updated to Meetly), resend it, set a
 * plan, suspend / reactivate, add webinar time (client.plan / client.status /
 * client.hours); a delivery Meetly does not take is retried at 1, 5, 30, 120
 * and 720 minutes by meetly:run, then left failed.
 */
class MeetlyAdminActionsTest extends MeetlyTestCase
{
    /** A GCash payment waiting for a person. */
    private function reviewPayment(): MeetlyPayment
    {
        $token = $this->checkoutToken();
        $this->reading = $this->goodReading(899.0, ['authenticity' => 40]);
        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'review');

        return MeetlyPayment::where('token', $token)->firstOrFail();
    }

    public function test_approving_pays_logs_the_sale_and_tells_meetly(): void
    {
        $payment = $this->reviewPayment();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('meetly-payments.approve'), ['id' => $payment->id, 'note' => 'Welcome to Pro!', 'adminNote' => 'Checked in the GCash app.'])
            ->assertRedirect(route('meetly-payments.show', ['id' => $payment->id]))
            ->assertSessionHas('success', 'Approved: the payment is paid and Meetly was told.');

        $payment->refresh();
        $this->assertSame(['paid', $admin->id, 'Welcome to Pro!', 'Checked in the GCash app.'], [$payment->status, (int) $payment->reviewedBy, $payment->note, $payment->adminNote]);
        $this->assertNotNull($payment->paidAt);
        $this->assertSame(1, DB::table('ecom_orders')->count());

        $events = $this->meetlyEvents('payment.updated');
        $this->assertSame(['review', 'paid'], array_map(fn ($e) => $e[1]['data']['status'], $events));
        [$request, $body] = end($events);
        $this->assertSignedForMeetly($request);
        $this->assertSame($payment->token, $body['data']['token']);
        $this->assertSame('Welcome to Pro!', $body['data']['note']);
        $this->assertNotNull($body['data']['reviewedAt']);
        $this->assertSame(MeetlyEvent::DELIVERED, MeetlyEvent::where('eventId', $body['id'])->value('status'));
        $this->assertSame((int) $admin->id, (int) MeetlyEvent::where('eventId', $body['id'])->value('createdBy'));

        // Paid: it cannot be approved or rejected again.
        $this->actingAs($admin)->post(route('meetly-payments.approve'), ['id' => $payment->id])->assertSessionHas('error');
        $this->actingAs($admin)->post(route('meetly-payments.reject'), ['id' => $payment->id, 'note' => 'No.'])->assertSessionHas('error');
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_rejecting_needs_a_reason_the_buyer_reads(): void
    {
        $payment = $this->reviewPayment();
        $admin = $this->admin();

        $this->actingAs($admin)->from(route('meetly-payments.show', ['id' => $payment->id]))
            ->post(route('meetly-payments.reject'), ['id' => $payment->id, 'note' => '  '])
            ->assertSessionHas('error', 'Say why, in words the buyer will read.');
        $this->assertSame('review', $payment->fresh()->status);

        $this->actingAs($admin)->post(route('meetly-payments.reject'), ['id' => $payment->id, 'note' => 'The receipt is for another account.'])
            ->assertSessionHas('success');
        $this->assertSame('rejected', $payment->fresh()->status);

        $last = collect($this->meetlyEvents('payment.updated'))->last();
        $this->assertSignedForMeetly($last[0]);
        $this->assertSame(['rejected', 'The receipt is for another account.'], [$last[1]['data']['status'], $last[1]['data']['note']]);
        $this->assertSame(0, DB::table('ecom_orders')->count());

        // A rejected payment can still be approved (the person changed their mind).
        $this->actingAs($admin)->post(route('meetly-payments.approve'), ['id' => $payment->id])->assertSessionHas('success');
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_a_failed_delivery_is_retried_on_the_schedule_then_failed(): void
    {
        $this->freezeTime();
        $payment = $this->reviewPayment();
        $this->meetlyStatus = 503;

        $this->actingAs($this->admin())->post(route('meetly-payments.approve'), ['id' => $payment->id])
            ->assertSessionHas('warning', fn ($m) => str_contains($m, 'Meetly did not take the event yet (Meetly answered 503: Down for maintenance.)'));

        $event = MeetlyEvent::where('paymentId', $payment->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame([MeetlyEvent::PENDING, 1, 503], [$event->status, $event->attempts, $event->lastHttpStatus]);
        $this->assertEquals(now()->addMinute()->startOfSecond(), $event->nextAttemptAt);
        $this->assertSame(['pending', 1], [$payment->fresh()->callbackStatus, (int) $payment->fresh()->callbackAttempts]);
        $sentBody = $this->meetlyEvents('payment.updated');
        $eventId = end($sentBody)[1]['id'];

        // Not due yet: nothing is sent.
        $calls = count($this->meetlyEvents());
        $this->travel(30)->seconds();
        Artisan::call('meetly:run');
        $this->assertCount($calls, $this->meetlyEvents());

        // 1, 5, 30, 120 then 720 minutes after each failure.
        $this->travel(30)->seconds();
        foreach ([[2, 5], [3, 30], [4, 120], [5, 720]] as [$attempts, $next]) {
            Artisan::call('meetly:run');
            $event->refresh();
            $this->assertSame([MeetlyEvent::PENDING, $attempts], [$event->status, $event->attempts]);
            $this->assertEquals(now()->addMinutes($next)->startOfSecond(), $event->nextAttemptAt, "after attempt $attempts");
            $this->travel($next)->minutes();
        }
        Artisan::call('meetly:run');
        $event->refresh();
        $this->assertSame([MeetlyEvent::FAILED, 6, null], [$event->status, $event->attempts, $event->nextAttemptAt]);
        $this->assertCount(6, (array) $event->attemptLog);
        $this->assertSame('failed', $payment->fresh()->callbackStatus);

        // Every retry carried the same event id (Meetly is idempotent by id).
        $ids = array_unique(array_map(fn ($e) => $e[1]['id'], array_filter($this->meetlyEvents('payment.updated'), fn ($e) => $e[1]['data']['status'] === 'paid')));
        $this->assertSame([$eventId], array_values($ids));
        $this->assertSame([1, 5, 30, 120, 720, null], array_map(fn ($n) => MeetlyCallbacks::retryDelay($n), [1, 2, 3, 4, 5, 6]));

        // Meetly is back: Resend makes a NEW event, delivered.
        $this->meetlyStatus = 200;
        $this->actingAs($this->admin())->post(route('meetly-payments.resend'), ['id' => $payment->id])->assertSessionHas('success', 'Sent to Meetly again.');
        $latest = MeetlyEvent::where('paymentId', $payment->id)->orderByDesc('id')->firstOrFail();
        $this->assertNotSame($eventId, $latest->eventId);
        $this->assertSame([MeetlyEvent::DELIVERED, 'delivered'], [$latest->status, $payment->fresh()->callbackStatus]);
    }

    public function test_a_waiting_event_can_be_delivered_by_hand(): void
    {
        $payment = $this->reviewPayment();
        $this->meetlyStatus = 500;
        $this->actingAs($this->admin())->post(route('meetly-payments.approve'), ['id' => $payment->id])->assertSessionHas('warning');
        $event = MeetlyEvent::orderByDesc('id')->firstOrFail();

        $this->meetlyStatus = 200;
        $this->actingAs($this->admin())->from(route('meetly-payments.show', ['id' => $payment->id]))
            ->post(route('meetly-events.retry'), ['id' => $event->id])->assertSessionHas('success', 'Delivered.');
        $this->assertSame([MeetlyEvent::DELIVERED, 2], [$event->fresh()->status, $event->fresh()->attempts]);
    }

    public function test_client_actions_send_signed_events(): void
    {
        $this->upsertClient('u_123', 'starter')->assertOk();
        $admin = $this->admin();
        $page = route('meetly-clients.show', ['ref' => 'u_123']);
        $act = fn (array $data) => $this->actingAs($admin)->post(route('meetly-clients.action'), $data + ['ref' => 'u_123']);
        $endsAt = now('Asia/Manila')->addMonths(3)->format('Y-m-d');

        $act(['action' => 'plan', 'plan' => 'pro', 'endsAt' => $endsAt, 'reason' => 'Comped for the beta.'])
            ->assertRedirect($page)->assertSessionHas('success', 'Plan set. Meetly has it.');
        $plan = $this->meetlyEvents('client.plan');
        $this->assertCount(1, $plan);
        $this->assertSignedForMeetly($plan[0][0]);
        $this->assertSame(['ref' => 'u_123', 'plan' => 'pro', 'reason' => 'Comped for the beta.'], array_intersect_key($plan[0][1]['data'], ['ref' => 1, 'plan' => 1, 'reason' => 1]));
        $this->assertStringStartsWith($endsAt.'T23:59:59', $plan[0][1]['data']['endsAt']);
        $this->assertStringEndsWith('+08:00', $plan[0][1]['data']['endsAt']);
        $this->assertSame('pro', MeetlyClient::where('ref', 'u_123')->value('plan'));

        // Down to Free: no end date.
        $act(['action' => 'plan', 'plan' => 'free', 'reason' => 'Refunded.'])->assertSessionHas('success');
        $this->assertSame(['ref' => 'u_123', 'plan' => 'free', 'endsAt' => null, 'reason' => 'Refunded.'], $this->meetlyEvents('client.plan')[1][1]['data']);
        // A paid plan needs an end date and a reason.
        $act(['action' => 'plan', 'plan' => 'business', 'reason' => 'x'])->assertSessionHas('error', 'A paid plan needs an end date.');
        $act(['action' => 'plan', 'plan' => 'business', 'endsAt' => $endsAt])->assertSessionHas('error');
        $this->assertCount(2, $this->meetlyEvents('client.plan'));

        $act(['action' => 'suspend', 'reason' => 'Chargeback.'])->assertSessionHas('success', 'Client suspended. Meetly has it.');
        $this->assertSame(['ref' => 'u_123', 'status' => 'suspended', 'reason' => 'Chargeback.'], $this->meetlyEvents('client.status')[0][1]['data']);
        // Meetly's next upsert hears it, and a checkout is refused.
        $this->upsertClient('u_123', 'free')->assertJsonPath('data.status', 'suspended')->assertJsonPath('data.note', 'Chargeback.');
        $this->postCheckout()->assertStatus(403);

        $act(['action' => 'activate', 'reason' => 'Resolved.'])->assertSessionHas('success');
        $this->assertSame(['ref' => 'u_123', 'status' => 'active', 'reason' => 'Resolved.'], $this->meetlyEvents('client.status')[1][1]['data']);
        $this->upsertClient('u_123', 'free')->assertJsonPath('data.status', 'active')->assertJsonPath('data.note', null);

        $act(['action' => 'hours', 'direction' => 'add', 'hours' => 25, 'validDays' => 30, 'reason' => 'Outage credit.'])->assertSessionHas('success', 'Webinar time added. Meetly has it.');
        $hours = $this->meetlyEvents('client.hours');
        $this->assertSignedForMeetly($hours[0][0]);
        $this->assertSame(['ref' => 'u_123', 'hours' => 25, 'validDays' => 30, 'reason' => 'Outage credit.'], $hours[0][1]['data']);

        $act(['action' => 'notes', 'notes' => 'VIP, call before suspending.'])->assertSessionHas('success');
        $this->assertSame('VIP, call before suspending.', MeetlyClient::where('ref', 'u_123')->value('notes'));
        $this->assertCount(5, $this->meetlyEvents());   // notes stay here

        // Meetly down: saved here, retried later.
        $this->meetlyStatus = 502;
        $act(['action' => 'hours', 'direction' => 'add', 'hours' => 5, 'validDays' => 7, 'reason' => 'Sorry.'])->assertSessionHas('warning');
        $this->assertSame(MeetlyEvent::PENDING, MeetlyEvent::orderByDesc('id')->value('status'));
    }

    public function test_events_wait_when_meetly_is_not_linked(): void
    {
        config(['meetly.app_url' => '']);
        $payment = $this->reviewPayment();

        $this->actingAs($this->admin())->post(route('meetly-payments.approve'), ['id' => $payment->id])->assertSessionHas('warning');
        $event = MeetlyEvent::orderByDesc('id')->firstOrFail();
        $this->assertSame(MeetlyEvent::PENDING, $event->status);
        $this->assertStringContainsString('MEETLY_APP_URL', $event->lastError);
        $this->assertSame([], $this->meetlyEvents());
    }
}
