<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use App\Models\PayAccount;
use App\Models\SalesOrder;
use App\Services\Payments\PaySettings;
use Illuminate\Support\Facades\DB;

/**
 * Settings > Payments' accounts on LemonJuice's checkouts (2026-12-29): several
 * GCash accounts and bank accounts, each with its QR; the buyer picks one, pays and
 * sends a screenshot (method + accountId), and the AI judges the receipt against
 * the account they paid into (kept on the payment as it was then). Every payment
 * shows in Sales & Orders as it changes.
 */
class MeetlyBankTransferTest extends MeetlyTestCase
{
    private function bank(array $over = []): PayAccount
    {
        return PayAccount::create(array_replace([
            'method' => 'bank', 'bankName' => 'BDO', 'accountName' => 'Dragon Scale Web Co.', 'accountNumber' => '0012 3456 7890',
            'branch' => 'Makati', 'note' => 'InstaPay is instant.', 'qrPath' => 'payments/qr/bdo.png', 'isEnabled' => true,
            'sortOrder' => 1, 'delete_status' => 'active',
        ], $over));
    }

    /** What the AI reads on a genuine bank app receipt to our BDO account. */
    private function bankReading(float $amount, array $over = []): array
    {
        return $this->goodReading($amount, array_replace([
            'app' => 'bank', 'kind' => 'instapay',
            'recipientName' => 'DRAGON SCALE WEB CO.', 'recipientNumber' => '001234567890', 'recipientBank' => 'BDO Unibank',
            'senderName' => 'LIA SANTOS', 'senderNumber' => null, 'referenceNumber' => 'FT2612291234',
            'notes' => 'A bank app InstaPay receipt.',
        ], $over));
    }

    public function test_a_bank_transfer_is_judged_against_the_bank_account_and_paid(): void
    {
        $bank = $this->bank();
        $token = $this->checkoutToken();

        $view = $this->signedGet('/api/meetly/v1/checkouts/'.$token)->assertOk()->json('data');
        $this->assertTrue($view['bankEnabled']);
        $this->assertCount(1, $view['accounts']['bank']);
        $this->assertSame(['id' => $bank->id, 'method' => 'bank', 'bankName' => 'BDO', 'accountName' => 'Dragon Scale Web Co.',
            'accountNumber' => '0012 3456 7890', 'accountNumberShown' => '0012 3456 7890', 'branch' => 'Makati',
            'qrUrl' => PaySettings::qrUrl('payments/qr/bdo.png'), 'note' => 'InstaPay is instant.'], $view['accounts']['bank'][0]);
        $this->assertSame(self::GCASH_NUMBER, $view['accounts']['gcash'][0]['accountNumber']);
        $this->assertSame(['enabled' => true], $this->signedGet('/api/meetly/v1/site')->json('data.bank'));

        // A bank transfer needs no GCash number to pay from.
        $this->reading = $this->bankReading(899.0);
        $data = $this->payGcash($token, ['method' => 'bank', 'accountId' => $bank->id, 'senderNumber' => null, 'reference' => 'FT2612291234'])
            ->assertOk()->json('data');
        $this->assertSame(['paid', 'bank'], [$data['status'], $data['method']]);
        $this->assertSame(['bankName' => 'BDO', 'accountName' => 'Dragon Scale Web Co.'], array_intersect_key($data['payAccount'], ['bankName' => 1, 'accountName' => 1]));

        $payment = MeetlyPayment::firstOrFail();
        $this->assertSame([$bank->id, 'BDO', 'bank'], [$payment->payAccountId, $payment->payAccount['bankName'], $payment->payAccount['method']]);
        $this->assertNull($payment->senderNumber);
        $checks = collect($payment->aiVerdict['checks'])->keyBy('key');
        $this->assertTrue($checks['recipient']['ok']);
        $this->assertStringContainsString('BDO ···· 7890', $checks['recipient']['label']);
        $this->assertSame('manual_bank', DB::table('ecom_orders')->value('paymentMethod'));

        // Sales & Orders has it at once (the payment's saved hook), as a paid bank transfer into that account.
        $row = SalesOrder::where('source', 'lemonjuice')->firstOrFail();
        $this->assertSame(['paid', 'bank', 'BDO · ···· 7890', 'meetly', 'LemonJuice.io', $bank->id],
            [$row->status, $row->method, $row->payAccountLabel, $row->businessKey, $row->company, $row->payAccountId]);
        $this->assertEquals(899, $row->amountPhp);

        // Later edits to the account never change what the payment was judged against.
        $bank->update(['accountNumber' => '9999 0000 1111']);
        $this->assertSame('0012 3456 7890', $payment->fresh()->payAccount['accountNumber']);
    }

    public function test_a_bank_receipt_to_another_account_waits_for_a_person(): void
    {
        $bank = $this->bank();
        $token = $this->checkoutToken();
        $this->reading = $this->bankReading(899.0, ['recipientName' => 'SOMEONE ELSE', 'recipientNumber' => '005566778899']);

        $this->payGcash($token, ['method' => 'bank', 'accountId' => $bank->id, 'senderNumber' => null, 'reference' => 'FT2612291234'])
            ->assertOk()->assertJsonPath('data.status', 'review');
        $payment = MeetlyPayment::firstOrFail();
        $this->assertSame('fail', $payment->aiVerdict['verdict']);
        $this->assertFalse(collect($payment->aiVerdict['checks'])->firstWhere('key', 'recipient')['ok']);
        $this->assertSame('review', SalesOrder::where('source', 'lemonjuice')->value('status'));

        // The number hidden on the receipt: the name and the bank (BDO Unibank = BDO) are enough.
        $this->assertTrue(\App\Services\Meetly\MeetlyReceiptCheck::bankMatches('BDO Unibank, Inc.', 'BDO'));
        $this->assertTrue(\App\Services\Meetly\MeetlyReceiptCheck::bankMatches('Bank of the Philippine Islands', 'BPI'));
        $this->assertNull(\App\Services\Meetly\MeetlyReceiptCheck::bankMatches('Metrobank', 'BDO'));
    }

    public function test_the_buyer_picks_one_of_several_gcash_accounts(): void
    {
        $second = PayAccount::create(['method' => 'gcash', 'label' => 'Second', 'accountName' => 'Second Account', 'accountNumber' => '09175550000',
            'nameOnReceipt' => 'SE****D A.', 'isEnabled' => true, 'sortOrder' => 9, 'delete_status' => 'active']);
        $token = $this->checkoutToken();
        $accounts = $this->signedGet('/api/meetly/v1/checkouts/'.$token)->json('data.accounts.gcash');
        $this->assertSame([self::GCASH_NUMBER, '09175550000'], array_column($accounts, 'accountNumber'));
        $this->assertFalse($this->signedGet('/api/meetly/v1/checkouts/'.$token)->json('data.bankEnabled'));

        // Paid into the second one: judged against the second one's number, not the main one's.
        $this->reading = $this->goodReading(899.0, ['recipientName' => 'SE•••D A.', 'recipientNumber' => '+63 917 555 0000']);
        $this->payGcash($token, ['accountId' => $second->id])->assertOk()->assertJsonPath('data.status', 'paid');
        $payment = MeetlyPayment::firstOrFail();
        $this->assertSame([$second->id, '09175550000'], [$payment->payAccountId, $payment->payAccount['accountNumber']]);
        $this->assertSame('GCash · 0917 555 0000', SalesOrder::where('source', 'lemonjuice')->value('payAccountLabel'));

        // The same receipt read as paid to the main account, sent for the second one: it does not match.
        $other = $this->checkoutToken(['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        $this->reading = $this->goodReading(MeetlyPayment::where('token', $other)->value('amount') + 0.0, ['referenceNumber' => '2023 796 539709']);
        $this->payGcash($other, ['accountId' => $second->id, 'reference' => '2023 796 539709'])->assertOk()->assertJsonPath('data.status', 'review');
    }

    public function test_an_account_that_no_longer_takes_payments_is_refused(): void
    {
        $off = PayAccount::create(['method' => 'gcash', 'accountName' => 'Off Account', 'accountNumber' => '09170001111',
            'isEnabled' => false, 'sortOrder' => 9, 'delete_status' => 'active']);
        $token = $this->checkoutToken();

        $this->payGcash($token, ['accountId' => $off->id])->assertStatus(422)->assertJsonPath('errors.accountId.0', 'That account no longer takes payments.');
        // No bank account at all: bank transfers are closed.
        $this->payGcash($token, ['method' => 'bank', 'senderNumber' => null])->assertStatus(503);
        // GCash still needs the number paid from; an unknown method is refused.
        $this->payGcash($token, ['senderNumber' => null])->assertStatus(422)->assertJsonPath('errors.senderNumber.0', 'Type the GCash number you paid from.');
        $this->payGcash($token, ['method' => 'cash'])->assertStatus(422)->assertJsonPath('errors.method.0', 'Choose GCash or a bank transfer.');
        $this->assertSame('pending', MeetlyPayment::firstOrFail()->status);
    }
}
