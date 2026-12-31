<?php

namespace Tests\Feature\Games;

use App\Models\GamePlayer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Games > Salpakan Tactics! > Support: the page and every call it makes to the
 * game server's /support endpoints, faked here the way the real ones answer
 * (nothing about support is kept in AXIS).
 */
class SalpakanSupportTest extends GamesTestCase
{
    /** The game's support requests by id, as GET /support/{id} answers them. */
    private array $tickets = [];

    /** What the game says about its mailer (false while MAIL_MAILER is log). */
    private bool $mailConfigured = true;

    /** Every call the fake saw: ['method', 'path', 'query', 'body']. */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tickets = [
            41 => self::ticket(41),
            42 => self::ticket(42, [
                'category' => 'account', 'subject' => "Can't log in", 'player_id' => null, 'username' => 'Ana', 'email' => 'ana@example.com',
                'guest' => true, 'platform' => 'web', 'player' => null, 'last_message_at' => '2026-11-30T09:00:00+00:00',
            ]),
            43 => self::ticket(43, [
                'category' => 'player', 'subject' => 'Rude in chat', 'status' => 'closed', 'awaiting_team' => false, 'last_message_at' => '2026-11-29T09:00:00+00:00',
            ]),
        ];
        Http::fake(['salpakan.test/*' => fn (Request $request) => $this->support($request)]);
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        foreach (['games-salpakan-support.index', 'games-salpakan-support.data', 'games-salpakan-support.show'] as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }
        $this->post(route('games-salpakan-support.reply'), ['id' => 41, 'message' => 'Hello'])->assertRedirect(route('login'));
        $this->post(route('games-salpakan-support.status'), ['id' => 41, 'status' => 'closed'])->assertRedirect(route('login'));
        $this->post(route('games-salpakan-support.close'), ['ids' => [41]])->assertRedirect(route('login'));

        $this->assertSame([], $this->calls);
    }

    public function test_the_page_renders_with_the_admins_first_name(): void
    {
        $this->actingAs($this->admin())->get(route('games-salpakan-support.index', ['id' => 41]))
            ->assertOk()
            ->assertSee('Support requests')
            ->assertSee('Waiting for us')
            ->assertSee('Reporting a player')
            ->assertSee('value="Test"', false)                                  // "Test Admin" signs as Test
            ->assertSee("Answers aren't emailed yet", false)                    // shown by the page when the game says so
            ->assertSee('const openId = 41;', false)
            ->assertSee(route('games-salpakan-support.index'), false)           // the sidebar's Support item
            ->assertDontSee(FakeGameServer::TOKEN);

        // The page itself doesn't wait for the game; its script loads the list.
        $this->assertSame([], $this->calls);
    }

    public function test_the_page_says_when_the_token_is_missing(): void
    {
        config(['games.salpakan.sync_token' => null]);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('games-salpakan-support.index'))
            ->assertOk()
            ->assertSee("SALPAKAN_SYNC_TOKEN isn't set", false);
        $this->actingAs($admin)->getJson(route('games-salpakan-support.data'))
            ->assertStatus(502)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'The support requests could not be loaded: SALPAKAN_SYNC_TOKEN is not set, so AXIS cannot talk to the game server.');

        $this->assertSame([], $this->calls);
    }

    public function test_the_list_asks_for_what_is_waiting_first_and_passes_the_filters_on(): void
    {
        $admin = $this->admin();

        $waiting = $this->actingAs($admin)->getJson(route('games-salpakan-support.data'))->assertOk()->assertJsonPath('success', true);
        $this->assertSame(['status' => 'all', 'awaiting' => '1', 'page' => '1', 'per_page' => '25'], $this->calls[0]['query']);
        $this->assertSame([42, 41], array_column($waiting->json('data'), 'id'));              // newest activity first
        $this->assertSame('Account', $waiting->json('data.0.categoryLabel'));
        $this->assertSame('Web', $waiting->json('data.0.platformLabel'));
        $this->assertTrue($waiting->json('data.0.guest'));
        $this->assertSame(['open' => 2, 'answered' => 0, 'closed' => 1, 'awaiting_team' => 2, 'mail_configured' => true], $waiting->json('counts'));
        $this->assertSame(['page' => 1, 'per_page' => 25, 'total' => 2, 'last_page' => 1], $waiting->json('meta'));

        $closed = $this->actingAs($admin)->getJson(route('games-salpakan-support.data', ['view' => 'closed']))->assertOk();
        $this->assertSame([43], array_column($closed->json('data'), 'id'));
        $this->assertSame('Reporting a player', $closed->json('data.0.categoryLabel'));
        $this->assertSame('Closed', $closed->json('data.0.statusLabel'));

        $this->actingAs($admin)->getJson(route('games-salpakan-support.data', ['view' => 'all', 'category' => 'account', 'search' => ' ana ', 'page' => 2]))->assertOk();
        $this->assertSame(['status' => 'all', 'category' => 'account', 'search' => 'ana', 'page' => '2', 'per_page' => '25'], end($this->calls)['query']);

        // Values the game doesn't know are left out rather than sent.
        $this->actingAs($admin)->getJson(route('games-salpakan-support.data', ['view' => 'nonsense', 'category' => 'spam', 'search' => ['x']]))->assertOk();
        $this->assertSame(['status' => 'all', 'awaiting' => '1', 'page' => '1', 'per_page' => '25'], end($this->calls)['query']);
    }

    public function test_a_request_opens_with_its_conversation_and_a_link_to_the_player(): void
    {
        $admin = $this->admin();
        $row = GamePlayer::create(['gameKey' => 'salpakan', 'remotePlayerId' => 12, 'username' => 'KapitanTikbalang', 'delete_status' => 'active']);

        $request = $this->actingAs($admin)->getJson(route('games-salpakan-support.show', ['id' => 41]))->assertOk()->json('data');
        $this->assertSame("The board froze.\nTwice.", $request['messages'][0]['body']);
        $this->assertSame('Bug', $request['categoryLabel']);
        $this->assertSame('Major', $request['player']['rank_name']);
        $this->assertSame('Android', $request['player']['lastPlatformLabel']);
        $this->assertSame(route('games-salpakan-players.show', ['id' => $row->id]), $request['playerUrl']);

        $guest = $this->actingAs($admin)->getJson(route('games-salpakan-support.show', ['id' => 42]))->assertOk()->json('data');
        $this->assertNull($guest['player']);
        $this->assertNull($guest['playerUrl']);
        $this->assertSame('ana@example.com', $guest['email']);

        $this->actingAs($admin)->getJson(route('games-salpakan-support.show', ['id' => 999]))
            ->assertNotFound()
            ->assertJsonPath('success', false);
        $this->actingAs($admin)->getJson(route('games-salpakan-support.show'))->assertNotFound();
    }

    public function test_an_answer_goes_to_the_game_and_says_how_the_player_gets_it(): void
    {
        $admin = $this->admin();

        $sent = $this->actingAs($admin)->postJson(route('games-salpakan-support.reply'), ['id' => 41, 'message' => "  Fixed in 1.4.3.\nThanks!  ", 'team_name' => 'Ana'])
            ->assertOk()
            ->assertJson(['success' => true, 'level' => 'success', 'emailed' => true, 'notifiedInGame' => true, 'message' => 'Sent. The player sees it in the game and by email.'])
            ->json('data');
        $this->assertSame(['message' => "Fixed in 1.4.3.\nThanks!", 'team_name' => 'Ana'], $this->callsTo('POST', 'support/41/reply')[0]['body']);
        $this->assertSame('answered', $sent['status']);
        $this->assertSame('team', end($sent['messages'])['author']);
        $this->assertSame('Ana', end($sent['messages'])['team_name']);

        // A guest gets it by email only.
        $this->actingAs($admin)->postJson(route('games-salpakan-support.reply'), ['id' => 42, 'message' => 'Try resetting your password.'])
            ->assertOk()
            ->assertJson(['notifiedInGame' => false, 'message' => 'Sent by email.']);
        $this->assertArrayNotHasKey('team_name', $this->callsTo('POST', 'support/42/reply')[0]['body']);

        // While the game's mail isn't set up: shown in the game, not emailed.
        $this->mailConfigured = false;
        $this->actingAs($admin)->postJson(route('games-salpakan-support.reply'), ['id' => 41, 'message' => 'One more thing.', 'team_name' => 'Ana'])
            ->assertOk()
            ->assertJson(['level' => 'success', 'emailed' => false, 'mailConfigured' => false,
                'message' => "Sent and shown in the game. Not emailed: email isn't set up on the game server yet."]);
        $this->actingAs($admin)->postJson(route('games-salpakan-support.reply'), ['id' => 42, 'message' => 'Hello?'])
            ->assertOk()
            ->assertJson(['level' => 'warning',
                'message' => "Saved, but the guest hasn't got it: guests only get answers by email, and email isn't set up on the game server yet."]);
    }

    public function test_an_answer_is_checked_before_it_is_sent(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->postJson(route('games-salpakan-support.reply'), ['id' => 41, 'message' => '   '])
            ->assertStatus(422)->assertJsonPath('message', 'Write the answer first.');
        $this->actingAs($admin)->postJson(route('games-salpakan-support.reply'), ['id' => 41, 'message' => str_repeat('a', 4001)])
            ->assertStatus(422)->assertJsonPath('message', 'The answer can be at most 4,000 characters.');
        $this->actingAs($admin)->postJson(route('games-salpakan-support.reply'), ['message' => 'Hello'])->assertStatus(422);
        $this->assertSame([], $this->calls);

        $this->actingAs($admin)->postJson(route('games-salpakan-support.reply'), ['id' => 41, 'message' => str_repeat('a', 4000)])->assertOk();
        $this->actingAs($admin)->postJson(route('games-salpakan-support.reply'), ['id' => 999, 'message' => 'Hello'])->assertNotFound();
    }

    public function test_a_request_can_be_closed_and_reopened(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->postJson(route('games-salpakan-support.status'), ['id' => 41, 'status' => 'closed'])
            ->assertOk()
            ->assertJson(['success' => true, 'message' => 'Closed.', 'data' => ['status' => 'closed', 'statusLabel' => 'Closed', 'awaiting_team' => false]]);
        $this->assertSame(['status' => 'closed'], $this->callsTo('PUT', 'support/41')[0]['body']);

        $this->actingAs($admin)->postJson(route('games-salpakan-support.status'), ['id' => 41, 'status' => 'open'])
            ->assertOk()
            ->assertJson(['message' => 'Reopened.', 'data' => ['status' => 'open']]);

        $this->actingAs($admin)->postJson(route('games-salpakan-support.status'), ['id' => 41, 'status' => 'deleted'])->assertStatus(422);
        $this->assertCount(2, $this->callsTo('PUT', 'support/41'));
    }

    public function test_ticked_requests_are_closed_together_and_leave_waiting_for_us(): void
    {
        $admin = $this->admin();
        $this->assertSame(2, $this->counts()['awaiting_team']);

        $this->actingAs($admin)->postJson(route('games-salpakan-support.close'), ['ids' => [41, 42, 41]])
            ->assertOk()
            ->assertJson(['success' => true, 'message' => '2 requests are closed.', 'data' => ['closed' => [41, 42], 'missing' => []]]);
        $this->assertSame(['status' => 'closed'], $this->callsTo('PUT', 'support/41')[0]['body']);
        $this->assertCount(1, $this->callsTo('PUT', 'support/41'), 'A request ticked twice is closed once.');
        $this->assertSame('closed', $this->tickets[42]['status']);
        $this->assertSame(0, $this->counts()['awaiting_team']);
        $this->assertSame(0, $this->counts()['open']);

        // One from its row, and one the game no longer has.
        $this->tickets[41]['status'] = 'open';
        $this->actingAs($admin)->postJson(route('games-salpakan-support.close'), ['ids' => [41, 999]])
            ->assertOk()
            ->assertJson(['success' => true, 'data' => ['closed' => [41], 'missing' => [999]]])
            ->assertJsonPath('message', "Request #41 is closed. Request #999 wasn't found (deleted along with the player's account?).");

        $this->actingAs($admin)->postJson(route('games-salpakan-support.close'), ['ids' => [999]])->assertNotFound()->assertJson(['success' => false]);
        $this->actingAs($admin)->postJson(route('games-salpakan-support.close'), ['ids' => []])->assertStatus(422)
            ->assertJsonPath('message', 'Tick the requests to close first.');
        $this->actingAs($admin)->postJson(route('games-salpakan-support.close'), ['ids' => range(1, 51)])->assertStatus(422);
    }

    public function test_the_game_refusing_the_token_is_shown_not_hidden(): void
    {
        config(['games.salpakan.sync_token' => 'wrong-token']);

        $this->actingAs($this->admin())->getJson(route('games-salpakan-support.data'))
            ->assertStatus(502)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'The support requests could not be loaded: The game server refused the sync token (401). Check that SALPAKAN_SYNC_TOKEN in AXIS matches the token the game server expects.');
    }

    /** A request as GET /support/{id} answers it (a signed-in player's, about a bug). */
    private static function ticket(int $id, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'category' => 'bug',
            'subject' => 'The board froze',
            'status' => 'open',
            'awaiting_team' => true,
            'player_id' => 12,
            'username' => 'KapitanTikbalang',
            'email' => 'kapitan@example.com',
            'guest' => false,
            'platform' => 'android',
            'client_build' => '1.4.2',
            'created_at' => '2026-11-30T08:00:00+00:00',
            'last_message_at' => '2026-11-30T08:00:00+00:00',
            'messages' => [
                ['id' => $id * 10, 'author' => 'player', 'team_name' => null, 'body' => "The board froze.\nTwice.", 'created_at' => '2026-11-30T08:00:00+00:00', 'emailed_at' => null],
            ],
            'player' => [
                'id' => 12, 'username' => 'KapitanTikbalang', 'email' => 'kapitan@example.com', 'rank_name' => 'Major', 'games_played' => 40,
                'credits' => 4850, 'ad_free' => false, 'created_at' => '2026-10-01T00:00:00+00:00', 'last_active_at' => '2026-11-30T07:50:00+00:00',
                'last_platform' => 'android',
            ],
        ], $overrides);
    }

    private function callsTo(string $method, string $path): array
    {
        return array_values(array_filter($this->calls, fn ($call) => $call['method'] === $method && $call['path'] === $path));
    }

    /** The game server's /api/axis/v1/support endpoints. */
    private function support(Request $request)
    {
        $path = trim(str_replace('/api/axis/v1', '', (string) parse_url($request->url(), PHP_URL_PATH)), '/');
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $body = in_array($request->method(), ['PUT', 'POST'], true) ? (json_decode((string) $request->body(), true) ?: []) : [];
        $this->calls[] = ['method' => $request->method(), 'path' => $path, 'query' => $query, 'body' => $body];

        if (($request->header('Authorization')[0] ?? '') !== 'Bearer ' . FakeGameServer::TOKEN) {
            return Http::response(['message' => 'Unauthenticated.'], 401);
        }
        if ($path === 'support' && $request->method() === 'GET') {
            return $this->list($query);
        }
        if ($path === 'support/summary') {
            return Http::response(['data' => $this->counts()]);
        }
        if (! preg_match('#^support/(\d+)(/reply)?$#', $path, $m) || ! isset($this->tickets[(int) $m[1]])) {
            return Http::response(['message' => 'Not found.'], 404);
        }
        $id = (int) $m[1];

        if (! empty($m[2]) && $request->method() === 'POST') {
            $hasEmail = (string) $this->tickets[$id]['email'] !== '';
            $this->tickets[$id]['messages'][] = [
                'id' => $id * 10 + count($this->tickets[$id]['messages']),
                'author' => 'team',
                'team_name' => $body['team_name'] ?? null,
                'body' => $body['message'],
                'created_at' => '2026-12-01T01:00:00+00:00',
                'emailed_at' => $hasEmail ? '2026-12-01T01:00:00+00:00' : null,   // the log mailer "sends" too
            ];
            $this->tickets[$id]['status'] = 'answered';
            $this->tickets[$id]['awaiting_team'] = false;
            $this->tickets[$id]['last_message_at'] = '2026-12-01T01:00:00+00:00';

            return Http::response([
                'data' => $this->tickets[$id],
                'emailed' => $hasEmail && $this->mailConfigured,
                'notified_in_game' => $this->tickets[$id]['player_id'] !== null,
            ]);
        }
        if ($request->method() === 'PUT') {
            $this->tickets[$id]['status'] = $body['status'];
            if ($body['status'] === 'closed') {
                $this->tickets[$id]['awaiting_team'] = false;
            }
        }

        return Http::response(['data' => $this->tickets[$id]]);
    }

    private function list(array $query)
    {
        $status = $query['status'] ?? 'all';
        $search = strtolower((string) ($query['search'] ?? ''));
        $rows = array_filter($this->tickets, fn (array $t) => ($status === 'all' || $t['status'] === $status)
            && (empty($query['awaiting']) || $t['awaiting_team'])
            && (empty($query['category']) || $t['category'] === $query['category'])
            && ($search === '' || str_contains(strtolower($t['subject'] . ' ' . $t['username'] . ' ' . $t['email']), $search) || (string) $t['id'] === $search));
        usort($rows, fn ($a, $b) => [$b['last_message_at'], $b['id']] <=> [$a['last_message_at'], $a['id']]);

        $perPage = (int) ($query['per_page'] ?? 50);
        $page = max(1, (int) ($query['page'] ?? 1));

        return Http::response([
            'data' => array_map(function (array $t) {
                $last = end($t['messages']);

                return [
                    'id' => $t['id'], 'player_id' => $t['player_id'], 'username' => $t['username'], 'email' => $t['email'], 'guest' => $t['guest'],
                    'category' => $t['category'], 'subject' => $t['subject'], 'status' => $t['status'], 'awaiting_team' => $t['awaiting_team'],
                    'message_count' => count($t['messages']), 'last_author' => $last['author'], 'last_preview' => mb_substr($last['body'], 0, 140),
                    'platform' => $t['platform'], 'created_at' => $t['created_at'], 'last_message_at' => $t['last_message_at'],
                ];
            }, array_slice($rows, ($page - 1) * $perPage, $perPage)),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => count($rows), 'last_page' => max(1, (int) ceil(count($rows) / $perPage))],
            'counts' => $this->counts(),
        ]);
    }

    private function counts(): array
    {
        $by = array_count_values(array_column($this->tickets, 'status'));

        return [
            'open' => $by['open'] ?? 0,
            'answered' => $by['answered'] ?? 0,
            'closed' => $by['closed'] ?? 0,
            'awaiting_team' => count(array_filter($this->tickets, fn (array $t) => $t['awaiting_team'])),
            'mail_configured' => $this->mailConfigured,
        ];
    }
}
