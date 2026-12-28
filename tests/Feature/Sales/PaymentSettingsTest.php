<?php

namespace Tests\Feature\Sales;

use App\Models\PayAccount;
use App\Services\Meetly\MeetlySettings;
use App\Services\Payments\PaySettings;
use App\Support\RgDb;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Settings > Payments: the GCash and bank accounts every web checkout shows (each
 * with its QR), the shared switches, and the main accounts copied to anee.io and
 * TouristGuide.ph when they are switched on there.
 */
class PaymentSettingsTest extends SalesTestCase
{
    private function addGcash(array $over = [])
    {
        return $this->actingAs($this->admin())->post(route('settings-payments.account'), array_merge([
            'method' => 'gcash', 'accountName' => 'Dragon Scale Web Co.', 'accountNumber' => '+63 917 123 4567',
            'nameOnReceipt' => 'DR****N SC**E W.', 'isEnabled' => '1',
        ], $over));
    }

    public function test_accounts_are_added_with_their_qr_and_the_first_ready_one_is_the_main_one(): void
    {
        $this->addGcash(['qrFile' => UploadedFile::fake()->image('qr.png', 300, 300)])
            ->assertRedirect(route('settings-payments.index'))->assertSessionHas('success', 'Added GCash · 0917 123 4567.');
        $first = PayAccount::firstOrFail();
        $this->assertSame(['gcash', '09171234567', 1], [$first->method, $first->accountNumber, (int) $first->sortOrder]);
        $this->assertStringStartsWith('payments/qr/', $first->qrPath);
        Storage::disk('public')->assertExists($first->qrPath);

        $this->actingAs($this->admin())->post(route('settings-payments.account'), [
            'method' => 'bank', 'bankName' => 'BDO', 'accountName' => 'Dragon Scale Web Co.', 'accountNumber' => '0012-3456-7890',
            'branch' => 'Makati', 'note' => 'Savings account', 'isEnabled' => '1',
        ])->assertSessionHas('success', 'Added BDO · ···· 7890.');
        $this->addGcash(['accountNumber' => '0918 765 4321', 'label' => 'Second'])->assertSessionHas('success');
        $second = PayAccount::where('accountNumber', '09187654321')->firstOrFail();

        $this->assertSame($first->id, PaySettings::main('gcash')->id);
        $this->assertSame('BDO', PaySettings::main('bank')->bankName);
        // LemonJuice reads the main GCash account under its old keys.
        $pay = MeetlySettings::pay();
        $this->assertSame(['09171234567', 'Dragon Scale Web Co.', 'DR****N SC**E W.', true], [$pay['gcashNumber'], $pay['gcashName'], $pay['gcashNameOnReceipt'], $pay['gcashEnabled']]);

        // Moved up: the second one is the main one.
        $this->actingAs($this->admin())->post(route('settings-payments.account-move'), ['id' => $second->id, 'dir' => 'up'])
            ->assertSessionHas('success', 'Moved GCash · 0918 765 4321 up.');
        $this->assertSame($second->id, PaySettings::main('gcash')->id);

        // Switched off: buyers no longer see it, and the next one is the main one.
        $this->actingAs($this->admin())->postJson(route('settings-payments.account-toggle'), ['id' => $second->id, 'on' => 0])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertFalse($second->fresh()->isEnabled);
        $this->assertSame($first->id, PaySettings::main('gcash')->id);
        $this->assertCount(1, PaySettings::accounts('gcash', true));

        // A new QR replaces the old picture, which goes.
        $old = $first->qrPath;
        $this->addGcash(['id' => $first->id, 'qrFile' => UploadedFile::fake()->image('new.png')])->assertSessionHas('success', 'Saved GCash · 0917 123 4567.');
        Storage::disk('public')->assertMissing($old);
        Storage::disk('public')->assertExists($first->fresh()->qrPath);

        // Removed: kept for the payments made into it, never shown.
        $this->actingAs($this->admin())->postJson(route('settings-payments.account-delete'), ['id' => $first->id])
            ->assertOk()->assertJsonPath('message', 'Removed GCash · 0917 123 4567. Buyers no longer see it.');
        $this->assertSame('deleted', $first->fresh()->delete_status);
        $this->assertNull(PaySettings::main('gcash'));   // the other is switched off
        $this->actingAs($this->admin())->postJson(route('settings-payments.account-delete'), ['id' => $first->id])->assertNotFound();
    }

    public function test_a_wrong_account_is_said_and_its_window_opens_again(): void
    {
        $this->addGcash(['accountNumber' => '12345'])->assertRedirect(route('settings-payments.index'))
            ->assertSessionHas('error', 'A GCash number looks like 09XXXXXXXXX.')->assertSessionHas('openAccount', 'new-gcash');
        $this->actingAs($this->admin())->post(route('settings-payments.account'), ['method' => 'bank', 'accountName' => 'Dragon Scale Web Co.', 'accountNumber' => '0012 3456'])
            ->assertSessionHas('error', 'Type the bank (e.g. BDO, BPI, UnionBank).')->assertSessionHas('openAccount', 'new-bank');
        $this->addGcash(['qrFile' => UploadedFile::fake()->create('qr.pdf', 10, 'application/pdf')])
            ->assertSessionHas('error', 'The QR code must be a picture (JPG, PNG or WebP).');
        $this->actingAs($this->admin())->post(route('settings-payments.account'), ['method' => 'card', 'accountName' => 'X', 'accountNumber' => '1234'])
            ->assertSessionHasErrors('method');
        $this->addGcash(['id' => 999])->assertSessionHas('error', 'That account is not there any more.');
        $this->assertSame(0, PayAccount::count());

        // Not complete: kept, but buyers do not see it.
        $this->addGcash(['isEnabled' => null])->assertSessionHas('success', 'Added GCash · 0917 123 4567. It is switched off: buyers do not see it.');
        $this->assertFalse(PaySettings::hasReady('gcash'));
    }

    public function test_the_switches_are_shared_and_the_main_accounts_are_copied_where_switched_on(): void
    {
        $this->addGcash(['qrFile' => UploadedFile::fake()->image('qr.png')]);
        $this->actingAs($this->admin())->post(route('settings-payments.account'), [
            'method' => 'bank', 'bankName' => 'BPI', 'accountName' => 'Dragon Scale Web Co.', 'accountNumber' => '1234 5678 90', 'branch' => 'Ortigas', 'isEnabled' => '1',
        ]);
        // anee.io's own fee and switches stay as they are; nothing is copied while the switch is off.
        DB::table('as_site_settings')->insert(['key' => 'pay.manual', 'value' => json_encode(['gcashNumber' => '09990000000', 'gcashFee' => 15, 'aiAutoApprove' => false])]);
        $this->assertSame([], \App\Services\Payments\PayMirror::apply());

        $this->actingAs($this->admin())->post(route('settings-payments.save'), [
            'aiCheck' => '1', 'reviewHours' => 24, 'receiptGuide' => 'Check the reference.', 'paypalEnabled' => '1', 'useOnAnee' => '1', 'useOnTouristGuide' => '1',
        ])->assertRedirect(route('settings-payments.index'))
            ->assertSessionHas('success', fn ($s) => str_starts_with($s, 'Payment settings saved.') && str_contains($s, 'anee.io now shows GCash · 0917 123 4567 and BPI · ···· 7890.')
                && str_contains($s, 'TouristGuide.ph\'s Gold Points page now shows GCash · 0917 123 4567'));

        $s = PaySettings::settings();
        $this->assertSame([true, false, 24, 'Check the reference.', true, false], [$s['aiCheck'], $s['aiAutoApprove'], $s['reviewHours'], $s['receiptGuide'], $s['paypalEnabled'], $s['paypalSandbox']]);
        $this->assertSame(24, MeetlySettings::pay()['reviewHours']);   // LemonJuice reads the same switches

        $anee = json_decode(DB::table('as_site_settings')->where('key', 'pay.manual')->value('value'), true);
        $gcash = PaySettings::main('gcash');
        $this->assertSame(['09171234567', 'DR****N SC**E W.', $gcash->qrPath, 15, false, 'BPI', '1234 5678 90', 'Ortigas'],
            [$anee['gcashNumber'], $anee['gcashName'], $anee['gcashQr'], $anee['gcashFee'], $anee['aiAutoApprove'], $anee['bankName'], $anee['bankAccountNumber'], $anee['bankBranch']]);

        $tg = RgDb::table('rg_settings')->whereIn('key', ['gcash_payee_name', 'gcash_payee_number'])->pluck('value', 'key')->all();
        $this->assertSame(['gcash_payee_name' => 'Dragon Scale Web Co.', 'gcash_payee_number' => '09171234567'], $tg);

        // Changing the main account copies it again; the anee.io QR is kept while anee.io shows it.
        $this->addGcash(['id' => $gcash->id, 'accountNumber' => '0917 000 1111'])->assertSessionHas('success');
        $this->assertSame('09170001111', RgDb::table('rg_settings')->where('key', 'gcash_payee_number')->value('value'));
        $this->assertStringContainsString('09170001111', DB::table('as_site_settings')->where('key', 'pay.manual')->value('value'));

        // The page shows what each business gets.
        $this->actingAs($this->admin())->get(route('settings-payments.index'))->assertOk()
            ->assertSee('GCash · 0917 000 1111')->assertSee('BPI · ···· 7890')->assertSee('soWho', false)
            ->assertSee(Storage::disk('public')->url($gcash->qrPath), false);

        $this->actingAs($this->admin())->post(route('settings-payments.save'), ['reviewHours' => 0])
            ->assertSessionHas('error');
        $this->assertSame(24, PaySettings::settings()['reviewHours']);
    }

    public function test_the_page_and_the_sidebar(): void
    {
        $this->actingAs($this->admin())->get(route('settings-payments.index'))->assertOk()
            ->assertSee('How buyers pay')->assertSee('Bank accounts')->assertSee('No bank account yet: buyers cannot pay by bank transfer.')->assertSee('Receipt check')->assertSee('t-settings-payments', false);
        $before = PaySettings::settings();
        auth()->logout();
        $this->get(route('settings-payments.index'))->assertRedirect();
        $this->post(route('settings-payments.save'), ['reviewHours' => 99, 'useOnAnee' => '1'])->assertRedirect();
        $this->assertSame($before, PaySettings::settings());
    }
}
