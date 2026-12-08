<?php

namespace Tests\Feature\Meetly;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * The client page's Account card: each action is one signed POST to Meetly's
 * /api/axis/v1/clients/{ref}/{action} carrying who did it; a password is sent
 * once and never stored, logged or flashed; delete needs the client's e-mail;
 * link e-mails are rate-limited.
 */
class MeetlyAccountCardTest extends MeetlyTestCase
{
    private const PASSWORD = 'N3w-Secret-Pass!';

    /** The account calls Meetly received: [path, body]. */
    private function accountCalls(): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => $pair[0]->method() === 'POST' && preg_match('#/api/axis/v1/clients/[^/]+/[a-z-]+$#', $pair[0]->url()))
            ->map(fn ($pair) => [(string) parse_url($pair[0]->url(), PHP_URL_PATH), json_decode($pair[0]->body(), true), $pair[0]])
            ->values()->all();
    }

    private function act(array $fields)
    {
        return $this->actingAs($this->admin('Ana Cruz', 'ana@example.test'))->post(route('meetly-clients.account'), $fields + ['ref' => 'u_123']);
    }

    public function test_each_action_is_a_signed_call_to_meetly_saying_who(): void
    {
        $this->upsertClient()->assertOk();
        $back = route('meetly-clients.show', ['ref' => 'u_123']);

        $this->actingAs($this->admin('Ana Cruz', 'ana@example.test'))->get($back)->assertOk()
            ->assertSee('Send password reset link')->assertSee('Set a new password')->assertSee('Delete account');

        $this->act(['action' => 'password-reset-link'])->assertRedirect($back)->assertSessionHas('success', 'Done in Meetly (password-reset-link).');
        $this->act(['action' => 'sign-in-link'])->assertSessionHas('success');
        $this->act(['action' => 'verify-email'])->assertSessionHas('success');
        $this->act(['action' => 'admin', 'make' => '1'])->assertSessionHas('success');
        $this->act(['action' => 'admin', 'make' => '0'])->assertSessionHas('success');
        $this->act(['action' => 'delete', 'confirmEmail' => 'LIA@example.ph'])->assertSessionHas('success');

        $calls = $this->accountCalls();
        $this->assertSame([
            '/api/axis/v1/clients/u_123/password-reset-link', '/api/axis/v1/clients/u_123/sign-in-link', '/api/axis/v1/clients/u_123/verify-email',
            '/api/axis/v1/clients/u_123/admin', '/api/axis/v1/clients/u_123/admin', '/api/axis/v1/clients/u_123/delete',
        ], array_column($calls, 0));
        foreach ($calls as [, $body, $request]) {
            $this->assertSame(['name' => 'Ana Cruz', 'email' => 'ana@example.test'], $body['by']);
            $this->assertArrayNotHasKey('password', $body);
            $this->assertSignedForMeetly($request);
        }
        $this->assertSame([true, false], [$calls[3][1]['make'], $calls[4][1]['make']]);
        $this->assertSame('LIA@example.ph', $calls[5][1]['confirmEmail']);
        // Direct calls, never events.
        $this->assertSame([], $this->meetlyEvents());
    }

    public function test_a_new_password_is_passed_on_once_and_never_kept(): void
    {
        $this->upsertClient()->assertOk();

        $this->act(['action' => 'password', 'password' => self::PASSWORD, 'password_confirmation' => 'something-else'])
            ->assertSessionHas('error', 'The two passwords do not match.');
        $this->act(['action' => 'password', 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHas('error');
        $this->assertSame([], $this->accountCalls());

        $this->act(['action' => 'password', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, 'notify' => '1'])
            ->assertSessionHas('success');
        $calls = $this->accountCalls();
        $this->assertCount(1, $calls);
        $this->assertSame([self::PASSWORD, true], [$calls[0][1]['password'], $calls[0][1]['notify']]);

        // Nowhere here: not the request log, not the session, not the events.
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(DB::table('meetly_api_requests')->get()));
        $this->assertSame(1, DB::table('meetly_api_requests')->where('path', '/api/axis/v1/clients/u_123/password')->where('direction', 'out')->count());
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(session()->all()));
        $this->assertNull(session()->getOldInput('password'));
        $this->assertSame(0, DB::table('meetly_events')->count());
    }

    public function test_delete_needs_the_clients_email_and_links_are_rate_limited(): void
    {
        $this->upsertClient()->assertOk();

        $this->act(['action' => 'delete', 'confirmEmail' => 'someone@example.ph'])
            ->assertSessionHas('error', 'The e-mail you typed is not this client\'s. Nothing was deleted.');
        $this->act(['action' => 'delete'])->assertSessionHas('error');
        $this->assertSame([], $this->accountCalls());

        for ($i = 0; $i < 3; $i++) {
            $this->act(['action' => 'sign-in-link'])->assertSessionHas('success');
        }
        $this->act(['action' => 'sign-in-link'])->assertSessionHas('error');
        $this->assertCount(3, $this->accountCalls());
        // The other link has its own count.
        $this->act(['action' => 'password-reset-link'])->assertSessionHas('success');
    }

    public function test_meetly_saying_no_and_unknown_clients_or_actions(): void
    {
        $this->upsertClient()->assertOk();
        $back = route('meetly-clients.show', ['ref' => 'u_123']);

        $this->accountStatus = 422;
        $this->act(['action' => 'admin', 'make' => '0'])->assertRedirect($back)->assertSessionHas('error', 'Meetly said no.');

        $this->act(['action' => 'explode'])->assertSessionHas('error', 'Unknown account action.');
        $this->act(['action' => 'verify-email', 'ref' => 'u_nobody'])->assertRedirect(route('meetly-clients.index'));

        config(['meetly.api_token' => '']);
        $this->accountStatus = 200;
        $this->act(['action' => 'verify-email'])->assertSessionHas('error', 'Meetly is not linked yet: set MEETLY_APP_URL and MEETLY_API_TOKEN.');
        $this->assertCount(1, $this->accountCalls());
    }
}
