<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyEvent;
use App\Models\MeetlyPayment;
use App\Services\Meetly\MeetlySettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * POST /checkouts/{token}/gcash: the receipt is stored, the AI reads it (faked),
 * the code judges; all checks passed → "paid" (logged into /ecom-orders and
 * sent to Meetly as payment.updated, signed); anything else → "review" with a
 * note for the buyer. A reference already used is refused (422).
 */
class MeetlyGcashTest extends MeetlyTestCase
{
    public function test_a_receipt_the_ai_confirms_is_paid_and_meetly_is_told(): void
    {
        $token = $this->checkoutToken();
        $bytes = $this->receiptBytes('good receipt');

        $data = $this->payGcash($token, [], $bytes)->assertOk()->json('data');
        $this->assertSame('paid', $data['status']);
        $this->assertSame('gcash', $data['method']);
        $this->assertSame(self::REF_NO, $data['reference']);
        $this->assertNull($data['note']);
        $this->assertStringEndsWith('+08:00', $data['paidAt']);

        $payment = MeetlyPayment::firstOrFail();
        $this->assertSame(['pass', 'pass', '1023796539709', '09171234567', 'Lia S.'],
            [$payment->aiStatus, $payment->aiVerdict['verdict'], $payment->referenceKey, $payment->senderNumber, $payment->senderName]);
        $this->assertSame(hash('sha256', $bytes), $payment->proofSha);
        $this->assertStringStartsWith('meetly/payments/', $payment->proofPath);
        Storage::disk('public')->assertExists($payment->proofPath);
        $this->assertSame('image/jpeg', $payment->proofMime);
        $this->assertTrue(collect($payment->aiVerdict['checks'])->every(fn ($c) => $c['ok'] === true));

        // The AI only READ the picture: it was never told the amount or our number.
        $sent = (string) collect(Http::recorded())->first(fn ($pair) => str_contains($pair[0]->url(), 'anthropic'))[0]->body();
        $this->assertStringContainsString('"image"', $sent);
        $this->assertStringNotContainsString('899.00', $sent);
        $this->assertStringNotContainsString(self::GCASH_NUMBER, $sent);
        $this->assertStringNotContainsString('0956 904 4144', $sent);

        // Meetly was told after the response, once, signed, with the Payment.
        $events = $this->meetlyEvents('payment.updated');
        $this->assertCount(1, $events);
        [$request, $body] = $events[0];
        $this->assertSignedForMeetly($request);
        $this->assertMatchesRegularExpression('/^evt_[0-9a-f-]{36}$/', $body['id']);
        $this->assertStringEndsWith('+08:00', $body['occurredAt']);
        $this->assertSame($data, $body['data']);
        $this->assertSame(['delivered', 1], [$payment->fresh()->callbackStatus, (int) $payment->fresh()->callbackAttempts]);
        $this->assertSame(MeetlyEvent::DELIVERED, MeetlyEvent::firstOrFail()->status);

        // The sale is in /ecom-orders, as a completed GCash order of the Meetly store.
        $order = DB::table('ecom_orders')->first();
        $this->assertSame('MLY-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT), $order->orderNumber);
        $this->assertSame(['complete', 'not_applicable', 'manual_gcash', 'not_required'],
            [$order->orderStatus, $order->shippingStatus, $order->paymentMethod, $order->paymentVerificationStatus]);
        $this->assertEquals(899, $order->grandTotal);
        $item = DB::table('ecom_order_items')->first();
        $this->assertSame(['LemonJuice Pro — 1 month', 'Meetly', 'access'], [$item->productName, $item->productStore, $item->productType]);
        $this->assertSame(1, DB::table('ecom_product_stores')->where('storeName', 'Meetly')->count());
        $this->assertSame((int) $order->id, (int) $payment->fresh()->ecomOrderId);

        // Paid: nothing more can be sent for it.
        $this->payGcash($token, ['reference' => '9999 888 777666'], $this->receiptBytes('again'))->assertStatus(409)
            ->assertJsonPath('message', 'This checkout is already paid.');
    }

    public function test_a_receipt_that_does_not_match_waits_for_a_person(): void
    {
        $token = $this->checkoutToken();
        $this->reading = $this->goodReading(89.9);   // the amount is off

        $data = $this->payGcash($token)->assertOk()->json('data');
        $this->assertSame('review', $data['status']);
        $this->assertSame('Thank you! A person is checking your payment. This usually takes up to 24 hours.', $data['note']);
        $this->assertNull($data['paidAt']);

        $payment = MeetlyPayment::firstOrFail();
        $this->assertSame('fail', $payment->aiStatus);
        $amount = collect($payment->aiVerdict['checks'])->firstWhere('key', 'amount');
        $this->assertFalse($amount['ok']);
        $this->assertSame('The receipt shows ₱89.90.', $amount['detail']);
        $this->assertSame(0, DB::table('ecom_orders')->count());

        // Meetly hears of the review too.
        $events = $this->meetlyEvents('payment.updated');
        $this->assertCount(1, $events);
        $this->assertSame('review', $events[0][1]['data']['status']);
    }

    public function test_an_unsure_reading_or_a_switched_off_ai_goes_to_review(): void
    {
        // The AI cannot read the reference: unsure.
        $this->reading = $this->goodReading(899.0, ['referenceNumber' => null]);
        $this->payGcash($this->checkoutToken())->assertOk()->assertJsonPath('data.status', 'review');
        $this->assertSame('unsure', MeetlyPayment::latest('id')->first()->aiStatus);

        // Auto-approve off: even a pass waits.
        $this->reading = $this->goodReading(899.0, ['referenceNumber' => '2023 796 539709']);
        MeetlySettings::savePay(['aiAutoApprove' => false, 'reviewHours' => 6]);
        $this->payGcash($this->checkoutToken(), ['reference' => '2023796539709'], $this->receiptBytes('second'))->assertOk()
            ->assertJsonPath('data.status', 'review')
            ->assertJsonPath('data.note', 'Thank you! A person is checking your payment. This usually takes up to 6 hours.');
        $this->assertSame('pass', MeetlyPayment::latest('id')->first()->aiStatus);

        // The AI check off: never asked.
        MeetlySettings::savePay(['aiCheck' => false, 'aiAutoApprove' => true]);
        $before = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'anthropic'))->count();
        $this->payGcash($this->checkoutToken(), ['reference' => '3023796539709'], $this->receiptBytes('third'))->assertOk()->assertJsonPath('data.status', 'review');
        $this->assertSame($before, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'anthropic'))->count());
        $this->assertSame('skipped', MeetlyPayment::latest('id')->first()->aiStatus);

        // The AI not set up in AniSystem: an error, a person looks.
        MeetlySettings::savePay(['aiCheck' => true]);
        DB::table('anisystem_ai_settings')->update(['isEnabled' => 0]);
        $this->payGcash($this->checkoutToken(), ['reference' => '4023796539709'], $this->receiptBytes('fourth'))->assertOk()->assertJsonPath('data.status', 'review');
        $this->assertSame('error', MeetlyPayment::latest('id')->first()->aiStatus);
        $this->assertSame(0, DB::table('ecom_orders')->count());
    }

    public function test_a_reference_already_used_is_refused(): void
    {
        $this->payGcash($this->checkoutToken())->assertOk()->assertJsonPath('data.status', 'paid');

        $second = $this->checkoutToken(['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        // Typed differently (no spaces): the same reference.
        $this->payGcash($second, ['reference' => '1023796539709'], $this->receiptBytes('other file'))->assertStatus(422)
            ->assertJsonPath('message', 'That reference number was already used for another payment. Check the number on your receipt.')
            ->assertJsonStructure(['errors' => ['reference']]);
        $this->assertSame('pending', MeetlyPayment::where('token', $second)->value('status'));
        $this->assertNull(MeetlyPayment::where('token', $second)->value('proofPath'));

        // A reference used on anee.io is one transaction too.
        DB::table('as_orders')->insert(['orderNumber' => 'AS-1', 'status' => 'paid', 'refNumber' => '5555 666 777888', 'created_at' => now()]);
        $this->payGcash($second, ['reference' => '5555666777888'], $this->receiptBytes('third file'))->assertStatus(422);

        // A cancelled checkout's reference is free again.
        $cancelled = $this->checkoutToken(['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        MeetlyPayment::where('token', $cancelled)->update(['referenceKey' => '7777888999000', 'status' => 'cancelled']);
        $this->reading = $this->goodReading(199.0, ['referenceNumber' => '7777 888 999000']);
        $this->payGcash($second, ['reference' => '7777 888 999000'], $this->receiptBytes('fourth file'))->assertOk()->assertJsonPath('data.status', 'paid');
    }

    public function test_bad_uploads_are_refused_with_errors(): void
    {
        $token = $this->checkoutToken();
        $uri = '/api/meetly/v1/checkouts/'.$token.'/gcash';

        $this->payGcash($token, [], null, false)->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['proof']]);
        $this->signedMultipart($uri, ['reference' => self::REF_NO, 'senderNumber' => '09171234567'], $this->upload('%PDF-1.4 not a picture', 'receipt.pdf'))
            ->assertStatus(422)->assertJsonPath('errors.proof.0', 'Upload the receipt as a picture (JPG, PNG or WebP).');
        $this->payGcash($token, ['senderNumber' => '12345'])->assertStatus(422)->assertJsonStructure(['errors' => ['senderNumber']]);
        $this->payGcash($token, ['reference' => ''])->assertStatus(422)->assertJsonStructure(['errors' => ['reference']]);

        // No payload field at all.
        $server = $this->transformHeadersToServerVars($this->signedHeaders('POST', $uri, '') + ['Content-Type' => 'multipart/form-data; boundary=----meetlytest']);
        $this->call('POST', $uri, [], [], ['proof' => $this->upload($this->receiptBytes())], $server)->assertStatus(422)->assertJsonStructure(['errors' => ['payload']]);

        // An unknown checkout.
        $this->payGcash(str_repeat('B', 40))->assertStatus(404);

        $this->assertSame('pending', MeetlyPayment::firstOrFail()->status);
        $this->assertSame([], $this->meetlyEvents());
    }

    public function test_gcash_closed_is_503(): void
    {
        $token = $this->checkoutToken();
        MeetlySettings::savePay(['gcashEnabled' => false]);

        $this->signedGet('/api/meetly/v1/checkouts/'.$token)->assertOk()->assertJsonPath('data.gcash', null);
        $this->payGcash($token)->assertStatus(503)->assertJsonStructure(['message']);
        $this->assertSame('pending', MeetlyPayment::firstOrFail()->status);
    }
}
