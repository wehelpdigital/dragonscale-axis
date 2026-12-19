<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoResearch;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Services\UbConnect;
use App\Modules\SeoManager\Services\Ubersuggest;
use App\Modules\SeoManager\Services\UbLookups;
use App\Modules\SeoManager\Support\UbError;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** The Ubersuggest connection: signing in, the token, asking, and what happens when it does not answer. */
class UbersuggestConnectTest extends SeoTestCase
{
    use FakesUbersuggest;

    /** Press Connect; the parameters of Ubersuggest's sign-in page it leads to. */
    private function begin(): array
    {
        $to = $this->actingAs($this->admin())->get('/seo-ubersuggest-connect')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith($this->mcp . '/authorize?', $to);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);

        return $q;
    }

    public function test_connecting_signs_in_on_ubersuggest_and_keeps_the_token_out_of_sight(): void
    {
        $this->fakeUbersuggest();
        $admin = $this->admin();
        $q = $this->begin();
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame($this->mcp . '/mcp', $q['resource']);
        $this->assertStringEndsWith('/seo-ubersuggest-callback', $q['redirect_uri']);
        // nothing about us or the admin is sent along
        $this->assertSame(['client_name' => 'SEO Manager', 'redirect_uris' => [$q['redirect_uri']], 'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'], 'token_endpoint_auth_method' => 'none', 'scope' => UbConnect::SCOPES], $this->ubSignIn[0][1]);

        $this->get('/seo-ubersuggest-callback?code=good-code&state=' . $q['state'])->assertRedirect(route('seo.settings') . '#ub')
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Ubersuggest is connected (owner@example.test)') && str_contains($m, 'starts by itself'));
        $swap = $this->ubSignIn[1][1];
        $this->assertSame(['authorization_code', 'good-code', $q['redirect_uri']], [$swap['grant_type'], $swap['code'], $swap['redirect_uri']]);
        $this->assertSame($q['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $swap['code_verifier'], true)), '+/', '-_'), '='), 'the verifier of that challenge');

        $s = SeoSetting::for($admin->id);
        $this->assertSame('at-1', $s->ub()['accessToken']);
        $this->assertStringNotContainsString('at-1', (string) $s->getRawOriginal('ubAuth'), 'kept encrypted');
        $this->assertSame('owner@example.test', $s->ubEmail);
        foreach (['/seo-settings', '/seo-research', '/seo-manager'] as $page) {
            $html = $this->actingAs($admin)->get($page)->assertOk()->getContent();
            foreach (['at-1', 'rt-1', $swap['code_verifier'], 'good-code', 'ubAuth'] as $secret) {
                $this->assertStringNotContainsString($secret, $html, $page);
            }
        }
        $this->assertArrayNotHasKey('ubAuth', $s->toArray());

        // the same address again does nothing: a sign-in works once
        $this->get('/seo-ubersuggest-callback?code=good-code&state=' . $q['state'])->assertSessionHas('error');
        $this->assertSame(1, $this->ubSignIns);

        // Test says it works and how many searches are left; Disconnect forgets it, and tells Ubersuggest
        $this->postJson('/seo-ubersuggest-test')->assertOk()->assertJsonPath('message', 'The connection works. Searches used today: 9 of 300.')->assertJsonPath('data.ub.connected', true);
        $res = $this->postJson('/seo-ubersuggest-disconnect')->assertOk()->assertJsonPath('data.ub.connected', false);
        $this->assertStringNotContainsString('at-1', $res->getContent());
        $this->assertNull(SeoSetting::for($admin->id)->ub());
        $this->assertSame(['/revoke', ['token' => 'rt-1', 'client_id' => 'ubersuggest-mcp']], end($this->ubSignIn));
        $this->postJson('/seo-ubersuggest-test')->assertStatus(422);
    }

    public function test_a_sign_in_that_was_not_ours_refused_or_too_old_connects_nothing(): void
    {
        $this->fakeUbersuggest();
        $admin = $this->admin();
        $bad = function (string $query, string $says) use ($admin) {
            $this->actingAs($admin)->get('/seo-ubersuggest-callback' . $query)->assertRedirect(route('seo.settings') . '#ub')->assertSessionHas('error', fn ($m) => str_contains($m, $says));
            $this->assertNull(SeoSetting::for($admin->id)->ub());
        };
        $bad('?code=good-code&state=made-up', 'started somewhere else');   // never pressed Connect
        $q = $this->begin();
        $bad('?code=good-code&state=made-up', 'started somewhere else');
        $bad('?code=good-code&state=' . $q['state'], 'started somewhere else');   // the wrong try used it up
        $q = $this->begin();
        $bad('?code=good-code&state[]=' . $q['state'], 'started somewhere else');
        $q = $this->begin();
        $bad('?error=access_denied&state=' . $q['state'], 'You did not allow it');
        $q = $this->begin();
        $bad('?code=wrong&state=' . $q['state'], 'code is not valid');
        $this->assertSame(0, $this->ubSignIns);

        // another admin in the same browser
        $q = $this->begin();
        $this->actingAs($this->admin('other@example.test'))->get('/seo-ubersuggest-callback?code=good-code&state=' . $q['state'])->assertSessionHas('error');
        $this->assertSame(0, $this->ubSignIns);
        $this->post('/logout');
        auth()->logout();
        $this->get('/seo-ubersuggest-connect')->assertRedirect('/login');
        $this->get('/seo-ubersuggest-callback?code=good-code')->assertRedirect('/login');
    }

    public function test_ubersuggest_down_while_connecting_is_said_on_the_settings_page(): void
    {
        Http::fake(['ubersuggest-mcp.neilpatelapi.com/*' => Http::failedConnection()]);
        $this->actingAs($this->admin())->get('/seo-ubersuggest-connect')->assertRedirect(route('seo.settings') . '#ub')->assertSessionHas('error', fn ($m) => str_contains($m, 'could not be reached'));
        $this->get('/seo-settings')->assertOk()->assertSee('could not be reached');
    }

    public function test_tokens_never_go_to_an_address_that_is_not_ubersuggests(): void
    {
        Http::fake([
            'ubersuggest-mcp.neilpatelapi.com/.well-known/*' => Http::response(['authorization_endpoint' => 'https://ubersuggest.com/api/oauth2/auth', 'token_endpoint' => 'https://evil.example/token',
                'registration_endpoint' => 'http://ubersuggest.com/register', 'revocation_endpoint' => 'https://ubersuggest.com.evil.example/revoke']),
            'ubersuggest-mcp.neilpatelapi.com/register' => Http::response(['client_id' => 'ubersuggest-mcp'], 201),
            'ubersuggest-mcp.neilpatelapi.com/token' => Http::response(['access_token' => 'at-9', 'expires_in' => 60]),
        ]);
        $b = UbConnect::begin('https://axis.example/seo-ubersuggest-callback');
        $this->assertStringStartsWith('https://ubersuggest.com/api/oauth2/auth?', $b['url'], 'its own other address is fine');
        try {
            UbConnect::for($this->admin()->id)->finish('good-code', $b);
        } catch (\RuntimeException $e) {
            // the stand-in above answers nothing after the token: not the point here
        }
        Http::assertSent(fn ($r) => $r->url() === $this->mcp . '/token');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.example'));
    }

    public function test_the_token_is_renewed_by_itself(): void
    {
        $s = $this->connectUbersuggest(30);   // it runs out in half a minute
        $this->assertSame(9, UbConnect::for($s->usersId)->call('user_limits')['usage']['account']['reports']['used']);
        $this->assertSame(1, $this->ubRenewals);
        $this->assertSame('at-2', $s->refresh()->ub()['accessToken']);
        $this->assertSame('rt-2', $s->ub()['refreshToken']);

        // refused although it should still work: renewed once, and the same question asked again
        $this->ubToken = 'at-changed-there';
        $this->assertNotEmpty(UbConnect::for($s->usersId)->call('user_limits'));
        $this->assertSame(2, $this->ubRenewals);
        $this->assertCount(2, $this->asked('user_limits'));

        // another worker renewed it a moment ago: its token is used, the old refresh token is not sent again
        $ub = UbConnect::for($s->usersId);
        $s->refresh()->setUb(['accessToken' => 'at-9', 'refreshToken' => 'rt-9'] + $s->ub());
        $s->save();
        $this->ubToken = 'at-9';
        $this->ubRefresh = 'rt-9';
        $this->assertNotEmpty($ub->call('user_limits'));
        $this->assertSame(2, $this->ubRenewals);

        // and when it cannot be renewed, the pages say to connect again
        $this->ubToken = 'at-gone';
        $this->ubRefresh = null;
        try {
            UbConnect::for($s->usersId)->call('user_limits');
            $this->fail('signed out');
        } catch (UbError $e) {
            $this->assertSame(UbError::SIGNED_OUT, $e->kind);
        }
        $this->assertFalse($s->refresh()->ubStatus()['connected']);
        $this->assertStringContainsString('sign in again', $s->ubStatus()['problem']);
    }

    public function test_answers_as_json_or_as_events_empty_ones_and_errors(): void
    {
        $s = $this->connectUbersuggest();
        $ub = UbConnect::for($s->usersId);
        $this->assertSame(5400, $ub->call('domain_overview', ['domain' => 'touristguide.ph'])['traffic']);
        $this->ubSse = true;
        $this->assertSame(5400, $ub->call('domain_overview', ['domain' => 'touristguide.ph'])['traffic']);
        $this->assertSame(5400, UbConnect::for($s->usersId)->call('domain_overview', ['domain' => 'touristguide.ph'])['traffic']);
        $this->ubSse = false;

        $kind = function ($answer) use ($ub) {
            $this->ubAnswers = ['x' => $answer];
            try {
                return $ub->call('x');
            } catch (UbError $e) {
                return $e->kind;
            }
        };
        $this->assertSame([], $kind([]));
        $this->assertSame(UbError::LIMIT, $kind('Error: You have reached your daily limit. Try again tomorrow.'));
        $this->assertSame(UbError::LIMIT, $kind('Error: 402 Client Error: upgrade your plan'));
        $this->assertSame(UbError::OFFLINE, $kind('Error: 429 Too Many Requests'));
        $this->assertSame(UbError::OFFLINE, $kind('Error: 502 Server Error: Bad Gateway'));
        $this->assertSame(UbError::PREPARING, $kind('Error: request timed out'));
        $this->assertSame(UbError::REFUSED, $kind('Error: domain is not valid'));
        $this->assertSame(UbError::OFFLINE, $kind(503));
        $this->assertSame(['ok' => 1], $kind(fn ($a, $n) => $n === 1 ? 503 : ['ok' => 1]), 'a hiccup is asked again');
        $this->assertSame(UbError::REFUSED, $kind(404));
    }

    public function test_look_ups_wait_when_ubersuggest_is_down_or_preparing_and_give_up_in_the_end(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $s = $this->connectUbersuggest();
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        $ask = fn (string $kind, string $q) => Ubersuggest::queue($s->usersId, $site, $kind, $q);

        // down: each waits its turn, and the worker stops asking instead of running through all of them
        $this->ubAnswers = array_fill_keys(['match_keywords', 'domain_top_pages', 'domain_keywords', 'backlinks'], 503);
        $jobs = [$ask('keyword_ideas', 'rice'), $ask('keyword_ideas', 'corn'), $ask('top_pages', 'touristguide.ph'), $ask('domain_keywords', 'touristguide.ph')];
        $this->assertSame(0, UbLookups::run($s->usersId, 100));
        $this->assertSame([1, 1, 1, 0], array_map(fn ($j) => $j->refresh()->tries, $jobs));
        $this->assertSame([SeoExtJob::QUEUED], SeoExtJob::distinct()->pluck('status')->all());

        // back: everything comes in
        $this->ubAnswers = [];
        $this->travel(2)->minutes();
        $this->assertSame(4, UbLookups::run($s->usersId, 100));
        $this->assertSame([SeoExtJob::DONE], SeoExtJob::distinct()->pluck('status')->all());
        $this->assertSame(6, $jobs[0]->refresh()->captured);

        // a report never ready, and one still growing: the first fails in the end, the second is kept as it is
        $this->ubAnswers = [
            'backlinks' => ['done' => false, 'backlinks' => []],
            'backlink_opportunity' => fn ($a) => ['done' => false] + self::ubReal('backlink_opportunity', $a),
        ];
        $never = $ask('backlinks', 'touristguide.ph');
        $part = $ask('backlink_opportunities', 'touristguide.ph');
        for ($i = 0; $i < 10; $i++) {
            UbLookups::run($s->usersId, 100);
            $this->travel(1)->minutes();
        }
        $this->assertSame(SeoExtJob::FAILED, $never->refresh()->status);
        $this->assertStringContainsString('still preparing', $never->error);
        $this->assertSame(UbLookups::TRIES, $never->tries);
        $this->assertCount(UbLookups::TRIES, $this->asked('backlinks'));
        $this->assertSame(SeoExtJob::DONE, $part->refresh()->status);
        $this->assertSame(4, $part->tries);
        $this->assertSame(['lakwatsero.ph', 'pinoytravel.ph'], SeoUbItem::where('kind', 'opportunity')->orderBy('domain')->pluck('domain')->all(), 'nobody can ask Wikipedia or bit.ly for a link');

        // a worker that died while asking: its look-up is asked again
        $this->ubAnswers = [];
        $died = $ask('keyword_ideas', 'mango');
        $died->update(['status' => SeoExtJob::SENT, 'sentAt' => now()->subMinutes(6)]);
        $this->assertSame(1, UbLookups::run($s->usersId, 100));
        $this->assertSame(SeoExtJob::DONE, $died->refresh()->status);

        // and only one worker asks at a time
        $ask('keyword_ideas', 'coconut');
        $lock = cache()->lock('seo-ub-lookups-' . $s->usersId, 60);
        $this->assertTrue($lock->get());
        $this->assertSame(0, UbLookups::run($s->usersId, 100));
        $lock->release();
        $this->assertSame(1, UbLookups::run($s->usersId, 100));
    }

    public function test_the_links_to_the_same_report_on_ubersuggests_site(): void
    {
        $this->assertSame('https://ubersuggest.com/en/research-topics/keyword-ideas?keyword=resort%20in%20batangas&lang=en&locId=2608', Ubersuggest::pageUrl('keyword_ideas', 'resort in batangas'));
        foreach (Ubersuggest::QUEUEABLE as $kind) {
            $this->assertMatchesRegularExpression('#^https://ubersuggest\.com/en/(research-topics|competitive-research|backlinks)/#', (string) Ubersuggest::pageUrl($kind, 'anee.io'), $kind);
        }
    }

    public function test_the_update_rewords_what_the_old_way_failed_with(): void
    {
        $site = $this->site('anisenso', 'https://anee.io');
        $make = fn (string $status, ?string $error) => SeoResearch::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'trigger' => 'auto',
            'status' => $status, 'plan' => [], 'error' => $error, 'delete_status' => 'active']);
        $old = $make(SeoResearch::FAILED, 'Ubersuggest answered none of the look-ups: is Chrome open with the SEO Helper on and signed in to Ubersuggest, with searches left today?');
        $other = $make(SeoResearch::FAILED, 'The site was removed.');
        $fine = $make(SeoResearch::DONE, null);

        (require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_20_100000_seo_manager_ubersuggest_connection.php'))->up();

        $this->assertStringContainsString('Connect Ubersuggest in Settings', $old->refresh()->error);
        $this->assertStringNotContainsString('SEO Helper', $old->error);
        $this->assertSame('The site was removed.', $other->refresh()->error);
        $this->assertNull($fine->refresh()->error);
    }
}
