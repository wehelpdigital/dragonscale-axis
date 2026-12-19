<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoUbCapture;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Support\SeoExtension;

/** The "DS AXIS SEO Helper" extension's API (/api/seo-ext/v1/*): it keeps what the admin looks at on Ubersuggest. */
class ExtensionTest extends SeoTestCase
{
    use FakesUbersuggest;

    private const PAGE = 'https://ubersuggest.com/en/research-topics/keyword-ideas?keyword=resort%20in%20batangas&lang=en&locId=2608';

    private function token(): string
    {
        return $this->actingAs($this->admin())->postJson('/seo-settings-ext-key')->assertOk()->json('data.token');
    }

    private function ext(string $token): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'X-Agent-Version' => '1.1.0', 'Accept' => 'application/json']);
    }

    private static function ideas(int $n, int $from = 1): string
    {
        $rows = [];
        for ($i = $from; $i < $from + $n; $i++) {
            $rows[] = ['keyword' => 'resort in batangas ' . $i, 'searchVolume' => 1000 + $i, 'seoDifficulty' => 30, 'cpc' => '0.42', 'trend' => [1, 2]];
        }

        return json_encode(['data' => ['suggestions' => $rows, 'meta' => ['credits' => 3]]]);
    }

    public function test_the_key_is_shown_once_kept_as_a_hash_and_a_wrong_key_is_refused(): void
    {
        $token = $this->token();
        $this->assertMatchesRegularExpression('/^seo_[A-Za-z0-9]{40}$/', $token);
        $s = SeoSetting::for($this->admin()->id);
        $this->assertSame(hash('sha256', $token), $s->extTokenHash);
        $this->assertStringNotContainsString($token, json_encode($this->actingAs($this->admin())->getJson('/seo-settings-ext-status')->json()));

        $this->getJson('/api/seo-ext/v1/ping')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer seo_wrongwrongwrongwrongwrongwrong'])->getJson('/api/seo-ext/v1/ping')->assertStatus(401);

        $this->ext($token)->getJson('/api/seo-ext/v1/ping')->assertOk()
            ->assertJsonPath('data.latest', SeoExtension::version())
            ->assertJsonPath('data.ubBase', 'https://ubersuggest.com');
        $s->refresh();
        $this->assertSame('1.1.0', $s->extVersion);
        $this->assertTrue($s->extStatus()['online']);

        // a new key replaces the old one
        $this->token();
        $this->ext($token)->getJson('/api/seo-ext/v1/ping')->assertStatus(401);
    }

    public function test_a_capture_keeps_the_raw_json_and_its_rows_and_one_pages_lists_add_up(): void
    {
        $token = $this->token();
        $site = $this->site('touristguideph', 'https://touristguide.ph');

        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => self::PAGE,
            'apiUrl' => 'https://ubersuggest.com/api/keyword_suggestions?keyword=resort%20in%20batangas&locId=2608',
            'body' => self::ideas(3),
        ])->assertOk()->assertJsonPath('data.kind', 'keyword_ideas')->assertJsonPath('data.rows', 3)
            ->assertJsonPath('data.query', 'resort in batangas');

        $cap = SeoUbCapture::first();
        $this->assertSame(self::ideas(3), $cap->payload);
        $item = SeoUbItem::orderBy('id')->first();
        $this->assertSame('keyword', $item->kind);
        $this->assertSame('resort in batangas 1', $item->keyword);
        $this->assertSame(1001, (int) $item->volume);
        $this->assertSame(30, (int) $item->difficulty);

        // the questions list of the same page a moment later adds its new rows only
        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => self::PAGE,
            'apiUrl' => 'https://ubersuggest.com/api/keyword_questions?keyword=resort%20in%20batangas',
            'body' => self::ideas(3, 3),
        ])->assertOk();
        $this->assertSame(5, SeoUbItem::count());

        // the same look-up the next day replaces them
        $this->travel(1)->days();
        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => self::PAGE,
            'apiUrl' => 'https://ubersuggest.com/api/keyword_suggestions?keyword=resort%20in%20batangas',
            'body' => self::ideas(2, 10),
        ])->assertOk();
        $this->assertSame(['resort in batangas 10', 'resort in batangas 11'], SeoUbItem::orderBy('id')->pluck('keyword')->all());

        // ticked ideas become tracked keywords of the site
        $this->actingAs($this->admin())->postJson('/seo-research-track', ['siteId' => $site->id, 'ids' => SeoUbItem::pluck('id')->all()])
            ->assertOk()->assertJsonPath('data.added', 2);
        $this->assertSame('ubersuggest', SeoKeyword::where('siteId', $site->id)->value('source'));
    }

    public function test_account_calls_other_sites_and_junk_are_never_kept(): void
    {
        $token = $this->token();

        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => self::PAGE, 'apiUrl' => 'https://ubersuggest.com/api/users/me',
            'body' => json_encode(['email' => 'someone@example.test', 'list' => [['keyword' => 'x', 'volume' => 1]]]),
        ])->assertOk()->assertJsonPath('data', null);
        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => 'https://www.google.com/search?q=x', 'apiUrl' => 'https://www.google.com/x', 'body' => self::ideas(2),
        ])->assertStatus(422);
        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => self::PAGE, 'apiUrl' => 'https://ubersuggest.com/api/flags', 'body' => json_encode(['darkMode' => true]),
        ])->assertOk()->assertJsonPath('data', null);
        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => self::PAGE, 'apiUrl' => 'https://ubersuggest.com/api/x', 'body' => 'not json',
        ])->assertOk()->assertJsonPath('data', null);

        $this->assertSame(0, SeoUbCapture::count());
        $this->assertSame(0, SeoUbItem::count());
    }

    public function test_the_new_sites_answers_are_kept_as_what_they_are(): void
    {
        $token = $this->token();
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        $send = fn (string $page, string $api, array $body, ?array $asked = null) => $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => 'https://ubersuggest.com/en/' . $page, 'apiUrl' => 'https://ubersuggest.com/api/' . $api, 'body' => json_encode($body), 'request' => $asked ? json_encode($asked) : null,
        ])->assertOk();

        // a keyword search is posted: what it asked for is in the request, not in the address
        $send('research-topics/keyword-ideas', 'match_keywords', self::ubReal('match_keywords', ['keywords' => ['Beach Resort']]), ['keywords' => ['Beach Resort'], 'locId' => 2608, 'language' => 'en'])
            ->assertJsonPath('data.kind', 'keyword_ideas')->assertJsonPath('data.query', 'Beach Resort')->assertJsonPath('data.rows', 6);
        // the domain pages ask with the address
        $send('competitive-research/traffic-overview?domain=touristguide.ph', 'domain_overview?domain=www.touristguide.ph&locId=2608', self::ubReal('domain_overview', ['domain' => 'touristguide.ph']))
            ->assertJsonPath('data.kind', 'domain_overview')->assertJsonPath('data.query', 'touristguide.ph')->assertJsonPath('data.site', $site->name);
        $send('competitive-research/traffic-overview?domain=touristguide.ph', 'domain_keywords?domain=touristguide.ph', self::ubReal('domain_keywords', ['domain' => 'touristguide.ph']))
            ->assertJsonPath('data.kind', 'domain_keywords')->assertJsonPath('data.rows', 2);
        $send('competitive-research/top-pages?domain=touristguide.ph', 'domain_top_pages?domain=touristguide.ph', self::ubReal('domain_top_pages', ['domain' => 'touristguide.ph']))
            ->assertJsonPath('data.kind', 'top_pages')->assertJsonPath('data.rows', 2);
        $send('backlinks/overview?domain=touristguide.ph', 'backlinks?domain=touristguide.ph', self::ubReal('backlinks', ['domain' => 'touristguide.ph']))
            ->assertJsonPath('data.kind', 'backlinks')->assertJsonPath('data.rows', 2);
        $send('backlinks/opportunity?domain=touristguide.ph', 'backlink_opportunity', self::ubReal('backlink_opportunity', []),
            ['positive_targets' => [['target' => 'travelph.com']], 'negative_targets' => [['target' => 'touristguide.ph', 'scope' => 'domain']]])
            ->assertJsonPath('data.kind', 'backlink_opportunities')->assertJsonPath('data.query', 'touristguide.ph');
        $this->assertSame(['backlink' => 2, 'keyword' => 9, 'opportunity' => 2, 'top_page' => 2], SeoUbItem::selectRaw('kind, count(*) n')->groupBy('kind')->orderBy('kind')->pluck('n', 'kind')->all());
        $news = SeoUbItem::where('domain', 'news.ph')->first();
        $this->assertSame(['https://news.ph/top-beaches', 55], [$news->url, $news->authority]);

        // the account's own calls are never kept, whatever they hold
        $n = SeoUbCapture::count();
        foreach (['get_token', 'user', 'user/tiers', 'user_action', 'search_history', 'geolocation', 'projects', 'projects/77/keywords'] as $api) {
            $send('research-topics/keyword-ideas', $api, ['list' => [['keyword' => 'x', 'volume' => 10], ['keyword' => 'y', 'volume' => 20]]])->assertJsonPath('data', null);
        }
        $this->assertSame($n, SeoUbCapture::count());
    }

    public function test_the_first_version_still_installed_gets_no_look_ups_and_does_no_harm(): void
    {
        $token = $this->token();
        $this->connectUbersuggest();
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        $this->actingAs($this->admin())->postJson('/seo-research-queue', ['kind' => 'keyword_ideas', 'query' => 'hotels in baguio', 'siteId' => $site->id])->assertOk();
        $job = SeoExtJob::firstOrFail();
        $this->ext($token)->getJson('/api/seo-ext/v1/ping')->assertOk()->assertJsonPath('data.jobsOn', true);
        $this->ext($token)->getJson('/api/seo-ext/v1/next')->assertOk()->assertJsonPath('data.job', null);
        $this->ext($token)->postJson('/api/seo-ext/v1/done', ['jobId' => $job->id, 'ok' => false, 'error' => 'Ubersuggest showed nothing'])->assertOk();
        $this->assertSame(SeoExtJob::QUEUED, $job->refresh()->status);
    }

    public function test_the_extension_handed_out_is_for_the_new_site_and_asks_chrome_for_little(): void
    {
        $m = json_decode(file_get_contents(SeoExtension::folder() . '/manifest.json'), true);
        $this->assertSame('1.1.0', SeoExtension::version());
        $this->assertSame(['storage'], $m['permissions']);
        foreach ($m['content_scripts'] as $c) {
            $this->assertContains('https://ubersuggest.com/*', $c['matches']);
        }
        $this->actingAs($this->admin())->get('/seo-settings-ext-download')->assertOk()->assertDownload('ds-axis-seo-helper-1.1.0.zip');
        $this->get('/seo-settings')->assertOk()->assertSee('Optional')->assertSee('Connect Ubersuggest')->assertDontSee('extJobsOn');
    }
}
