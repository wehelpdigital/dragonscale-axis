<?php

namespace Tests\Feature\Meetly;

use App\Services\Meetly\MeetlySignature;
use Illuminate\Support\Facades\DB;

/**
 * The signature on /api/meetly/v1/* (contract: Bearer + X-Meetly-Timestamp
 * within 300 s + X-Meetly-Signature = hex HMAC-SHA256 of "{ts}.{canonical}"):
 * accepted when right, refused in the contract's failure shape otherwise, and
 * every call written to meetly_api_requests.
 */
class MeetlySignatureTest extends MeetlyTestCase
{
    public function test_the_scheme_is_the_contracts(): void
    {
        $this->assertSame(hash_hmac('sha256', '1700000000.{"a":1}', 's3cret'), MeetlySignature::sign('s3cret', 1700000000, '{"a":1}'));
        $this->assertSame('GET /api/meetly/v1/site', MeetlySignature::requestLine('get', '/api/meetly/v1/site'));
        // Top-level keys sorted, RFC 3986 (spaces as %20).
        $this->assertSame('GET /api/meetly/v1/clients/u_1/payments?a=1&b=x%20y&z=2',
            MeetlySignature::requestLine('GET', '/api/meetly/v1/clients/u_1/payments', ['z' => '2', 'b' => 'x y', 'a' => '1']));

        $headers = MeetlySignature::headers('s3cret', 'POST', '/api/axis/v1/events', '{"id":"evt_1"}', [], 1700000000);
        $this->assertSame('Bearer s3cret', $headers['Authorization']);
        $this->assertSame('1700000000', $headers['X-Meetly-Timestamp']);
        $this->assertSame(hash_hmac('sha256', '1700000000.{"id":"evt_1"}', 's3cret'), $headers['X-Meetly-Signature']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $headers['X-Meetly-Request-Id']);

        $get = MeetlySignature::headers('s3cret', 'GET', '/api/axis/v1/clients/u_1', null, [], 1700000000);
        $this->assertSame(hash_hmac('sha256', '1700000000.GET /api/axis/v1/clients/u_1', 's3cret'), $get['X-Meetly-Signature']);
    }

    public function test_a_signed_call_is_accepted(): void
    {
        $this->signedGet('/api/meetly/v1/site')->assertOk()->assertJsonPath('data.currency', 'PHP');
        // A query is part of what is signed.
        $this->signedGet('/api/meetly/v1/site', ['v' => '1', 'a' => 'b c'])->assertOk();
        // POST: the raw JSON body.
        $this->upsertClient()->assertOk()->assertJsonPath('data.ref', 'u_123');

        $log = DB::table('meetly_api_requests')->where('direction', 'in')->orderBy('id')->get();
        $this->assertCount(3, $log);
        $this->assertSame(['/api/meetly/v1/site', 200, null], [$log[0]->path, (int) $log[0]->status, $log[0]->errorCode]);
        $this->assertSame('b7d1c1a4-5a1e-4f0e-9a51-7a3f2f0b1c2d', $log[0]->requestId);
    }

    public function test_bad_calls_are_refused_with_a_message(): void
    {
        $path = '/api/meetly/v1/site';
        $refuse = function (array $headers, int $status = 401, string $uri = '/api/meetly/v1/site') {
            $response = $this->call('GET', $uri, [], [], [], $this->transformHeadersToServerVars($headers));
            $response->assertStatus($status)->assertJsonStructure(['message']);
            $this->assertArrayNotHasKey('data', $response->json());

            return $response;
        };

        // No credentials at all, a wrong bearer.
        $refuse(['Accept' => 'application/json']);
        $refuse(array_replace($this->signedHeaders('GET', $path), ['Authorization' => 'Bearer wrong-secret']));
        // Signed with another secret (right bearer).
        $refuse(array_replace($this->signedHeaders('GET', $path, '', [], null, 'another-secret'), ['Authorization' => 'Bearer '.self::SECRET]));
        // Timestamps more than 300 s off, either way; and not a number.
        $refuse($this->signedHeaders('GET', $path, '', [], time() - 301))->assertJsonPath('message', fn ($m) => str_contains($m, '300 seconds'));
        $refuse($this->signedHeaders('GET', $path, '', [], time() + 301));
        $refuse(array_replace($this->signedHeaders('GET', $path), ['X-Meetly-Timestamp' => 'yesterday']));
        // No signature, a signature for another path, a query that was not signed.
        $refuse(array_replace($this->signedHeaders('GET', $path), ['X-Meetly-Signature' => '']));
        $refuse($this->signedHeaders('GET', '/api/meetly/v1/clients/u_1/payments'));
        $refuse($this->signedHeaders('GET', $path, '', ['a' => '1']), 401, $path.'?a=2');
        // 299 s off is still inside the window.
        $this->call('GET', $path, [], [], [], $this->transformHeadersToServerVars($this->signedHeaders('GET', $path, '', [], time() - 299)))->assertOk();

        $codes = DB::table('meetly_api_requests')->where('direction', 'in')->orderBy('id')->pluck('errorCode')->all();
        $this->assertSame(['unauthorized', 'unauthorized', 'bad_signature', 'stale_timestamp', 'stale_timestamp', 'stale_timestamp',
            'bad_signature', 'bad_signature', 'bad_signature', null], $codes);
    }

    public function test_a_changed_body_is_refused(): void
    {
        $body = ['ref' => 'u_123', 'plan' => 'free'];
        $signedFor = (string) json_encode($body);
        $sent = (string) json_encode(['ref' => 'u_123', 'plan' => 'business']);
        $server = $this->transformHeadersToServerVars($this->signedHeaders('POST', '/api/meetly/v1/clients', $signedFor) + ['Content-Type' => 'application/json']);

        $this->call('POST', '/api/meetly/v1/clients', [], [], [], $server, $sent)->assertStatus(401)
            ->assertJsonPath('message', 'The request signature does not match.');
        $this->assertDatabaseCount('meetly_clients', 0);
    }

    public function test_a_multipart_call_is_signed_by_its_payload_field(): void
    {
        $token = $this->checkoutToken();
        $payload = (string) json_encode(['reference' => self::REF_NO, 'senderNumber' => '09171234567', 'senderName' => null, 'ip' => '203.0.113.9']);
        $uri = '/api/meetly/v1/checkouts/'.$token.'/gcash';

        // Signed over something other than the payload field: refused before anything is stored.
        $server = $this->transformHeadersToServerVars($this->signedHeaders('POST', $uri, '{"reference":"other"}')
            + ['Content-Type' => 'multipart/form-data; boundary=----meetlytest']);
        $this->call('POST', $uri, ['payload' => $payload], [], ['proof' => $this->upload($this->receiptBytes())], $server)->assertStatus(401);
        $this->assertNull(DB::table('meetly_payments')->value('proofPath'));

        // Signed over the payload field: accepted.
        $this->payGcash($token)->assertOk();
    }

    public function test_without_a_token_configured_the_api_is_closed(): void
    {
        config(['meetly.api_token' => '']);

        $this->signedGet('/api/meetly/v1/site')->assertStatus(503)->assertJsonStructure(['message']);
        $this->assertSame('not_configured', DB::table('meetly_api_requests')->value('errorCode'));
    }
}
