<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyClient;
use App\Services\Meetly\MeetlySettings;

/**
 * GET /site (plans, webinar time, storage packs, GCash, PayPal, support email, as the contract
 * shapes them) and POST /clients (the upsert that never touches the status
 * AXIS decided).
 */
class MeetlySiteAndClientsTest extends MeetlyTestCase
{
    private const PLAN_KEYS = ['key', 'name', 'price', 'yearlyPrice', 'maxParticipants', 'maxMeetingMinutes', 'monthlyMinutes',
        'storageMb', 'transcriptionMinutes', 'aiClips', 'watermark', 'active'];

    public function test_the_site_payload_has_the_contracts_shape_and_defaults(): void
    {
        $data = $this->signedGet('/api/meetly/v1/site')->assertOk()
            ->assertJsonStructure(['data' => [
                'currency',
                'plans' => ['free' => self::PLAN_KEYS, 'starter' => self::PLAN_KEYS, 'pro' => self::PLAN_KEYS, 'business' => self::PLAN_KEYS],
                'hourPack' => ['enabled', 'hours', 'price', 'validDays', 'maxPacks'],
                'storagePacks' => [['key', 'label', 'mb', 'price', 'validDays', 'gcashOnly']],
                'gcash' => ['enabled', 'accountName', 'accountNumber', 'qrUrl', 'note'],
                'paypal' => ['enabled', 'mode'],
                'supportEmail',
            ]])->json('data');

        $this->assertSame('PHP', $data['currency']);
        $this->assertSame(['free', 'starter', 'pro', 'business'], array_keys($data['plans']));
        $this->assertEquals(['key' => 'free', 'name' => 'Free', 'price' => 0, 'yearlyPrice' => 0, 'maxParticipants' => 2, 'maxMeetingMinutes' => 1440,
            'monthlyMinutes' => 600, 'storageMb' => 500, 'transcriptionMinutes' => 30, 'aiClips' => false, 'watermark' => true, 'active' => true, 'priceUsd' => 0, 'yearlyPriceUsd' => 0], $data['plans']['free']);
        $this->assertEquals(['key' => 'starter', 'name' => 'Starter', 'price' => 199, 'yearlyPrice' => 1990, 'maxParticipants' => 10, 'maxMeetingMinutes' => 1440,
            'monthlyMinutes' => 0, 'storageMb' => 1024, 'transcriptionMinutes' => 120, 'aiClips' => true, 'watermark' => false, 'active' => true, 'priceUsd' => 6.99, 'yearlyPriceUsd' => 69.99], $data['plans']['starter']);
        $this->assertEquals(['key' => 'pro', 'name' => 'Pro', 'price' => 899, 'yearlyPrice' => 8990, 'maxParticipants' => 50, 'maxMeetingMinutes' => 480,
            'monthlyMinutes' => 0, 'storageMb' => 51200, 'transcriptionMinutes' => 600, 'aiClips' => true, 'watermark' => false, 'active' => true, 'priceUsd' => 0, 'yearlyPriceUsd' => 0], $data['plans']['pro']);
        $this->assertEquals(['key' => 'business', 'name' => 'Business', 'price' => 2499, 'yearlyPrice' => 24990, 'maxParticipants' => 100, 'maxMeetingMinutes' => 720,
            'monthlyMinutes' => 0, 'storageMb' => 204800, 'transcriptionMinutes' => 1500, 'aiClips' => true, 'watermark' => false, 'active' => true, 'priceUsd' => 0, 'yearlyPriceUsd' => 0], $data['plans']['business']);
        $this->assertEquals(['enabled' => true, 'hours' => 2, 'price' => 150, 'validDays' => 365, 'maxPacks' => 50, 'priceUsd' => 4.99], $data['hourPack']);
        $this->assertEquals([['5gb', 5120, 7, true], ['20gb', 20480, 26, true], ['50gb', 51200, 65, false], ['100gb', 102400, 129, false], ['250gb', 256000, 322, false]],
            array_map(fn ($p) => [$p['key'], $p['mb'], $p['price'], $p['gcashOnly']], $data['storagePacks']));
        $this->assertArrayNotHasKey('credits', $data);
        $this->assertSame(['enabled' => true, 'accountName' => self::GCASH_NAME, 'accountNumber' => self::GCASH_NUMBER, 'qrUrl' => null, 'note' => null], $data['gcash']);
        $this->assertSame(['enabled' => false, 'mode' => 'live'], $data['paypal']);
        $this->assertSame('help@meetly.test', $data['supportEmail']);
        $this->assertIsBool($data['plans']['pro']['aiClips']);
        $this->assertIsInt($data['plans']['pro']['maxParticipants']);
    }

    public function test_the_site_follows_the_settings(): void
    {
        MeetlySettings::savePlans(['pro' => ['price' => 999, 'maxParticipants' => 60], 'business' => ['active' => false]]);
        MeetlySettings::saveHourPack(['price' => 180]);
        MeetlySettings::saveStoragePrices(['20gb' => 120, 'unknown' => 5]);
        MeetlySettings::savePay(['gcashEnabled' => false, 'paypalEnabled' => true, 'supportEmail' => '', 'gcashNote' => 'Send the exact amount.']);

        $data = $this->signedGet('/api/meetly/v1/site')->assertOk()->json('data');
        $this->assertEquals(999, $data['plans']['pro']['price']);
        $this->assertSame(60, $data['plans']['pro']['maxParticipants']);
        $this->assertEquals(8990, $data['plans']['pro']['yearlyPrice']);
        $this->assertFalse($data['plans']['business']['active']);
        $this->assertEquals([180, 2], [$data['hourPack']['price'], $data['hourPack']['hours']]);
        $this->assertEquals([7, 120, 65, 129, 322], array_column($data['storagePacks'], 'price'));
        $this->assertFalse($data['gcash']['enabled']);
        $this->assertTrue($data['paypal']['enabled']);   // switched on, with MEETLY_PAYPAL_* set
        $this->assertNull($data['supportEmail']);

        // Free cannot be switched off or priced.
        MeetlySettings::savePlans(['free' => ['active' => false, 'price' => 50]]);
        $free = $this->signedGet('/api/meetly/v1/site')->json('data.plans.free');
        $this->assertTrue($free['active']);
        $this->assertEquals(0, $free['price']);
    }

    public function test_a_client_is_made_then_updated(): void
    {
        $this->upsertClient('u_123', 'pro')->assertOk()->assertExactJson(['data' => ['ref' => 'u_123', 'status' => 'active', 'note' => null]]);

        $client = MeetlyClient::where('ref', 'u_123')->firstOrFail();
        $this->assertSame(['Lia Santos', 'lia@example.ph', '09171234567', 'pro', 'active'], [$client->name, $client->email, $client->phone, $client->plan, $client->status]);
        $this->assertSame(12, $client->stat('meetings'));
        $this->assertSame(5368709120, $client->stat('storageBytes'));
        $this->assertNotNull($client->planEndsAt);
        $this->assertNotNull($client->syncedAt);
        $this->assertSame('pro', $client->effectivePlan());

        // Sent again: the same row, updated.
        $this->upsertClient('u_123', 'business', ['name' => 'Lia S. Santos', 'stats' => ['meetings' => 13]])->assertOk();
        $this->assertSame(1, MeetlyClient::count());
        $client->refresh();
        $this->assertSame(['Lia S. Santos', 'business', 13, 0], [$client->name, $client->plan, $client->stat('meetings'), $client->stat('recordings')]);

        // A plan whose end has passed counts as Free.
        $this->upsertClient('u_123', 'pro', ['planEndsAt' => now('Asia/Manila')->subDay()->toIso8601String()])->assertOk();
        $this->assertSame('free', $client->fresh()->effectivePlan());
    }

    public function test_the_upsert_never_changes_a_suspension(): void
    {
        $this->upsertClient()->assertOk();
        MeetlyClient::where('ref', 'u_123')->update(['status' => 'suspended', 'statusReason' => 'Chargeback on the last payment.', 'notes' => 'Admin only.']);

        $this->upsertClient()->assertOk()
            ->assertExactJson(['data' => ['ref' => 'u_123', 'status' => 'suspended', 'note' => 'Chargeback on the last payment.']]);
        $client = MeetlyClient::where('ref', 'u_123')->first();
        $this->assertSame(['suspended', 'Admin only.'], [$client->status, $client->notes]);
    }

    public function test_a_bad_client_is_refused_with_errors(): void
    {
        $this->upsertClient('bad ref!')->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['ref']]);
        $this->upsertClient('u_1', 'pro', ['email' => 'not-an-email', 'stats' => ['meetings' => -1]])->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['email', 'stats.meetings']]);
        $this->signedJson('POST', '/api/meetly/v1/clients', ['ref' => 'u_1'])->assertStatus(422)->assertJsonStructure(['errors' => ['plan']]);
        $this->assertDatabaseCount('meetly_clients', 0);
    }
}
