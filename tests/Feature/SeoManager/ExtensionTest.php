<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoUbCapture;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Support\SeoExtension;

/** The "DS AXIS SEO Helper" extension's API (/api/seo-ext/v1/*) and the look-ups queued for it. */
class ExtensionTest extends SeoTestCase
{
    private const PAGE = 'https://app.neilpatel.com/en/ubersuggest/keyword_ideas?keyword=resort%20in%20batangas&lang=en&locId=2608';

    private function token(): string
    {
        return $this->actingAs($this->admin())->postJson('/seo-settings-ext-key')->assertOk()->json('data.token');
    }

    private function ext(string $token): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'X-Agent-Version' => '1.0.0', 'Accept' => 'application/json']);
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
            ->assertJsonPath('data.jobsOn', true);
        $s->refresh();
        $this->assertSame('1.0.0', $s->extVersion);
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
            'apiUrl' => 'https://app.neilpatel.com/api/keyword_suggestions?keyword=resort%20in%20batangas&locId=2608',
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
            'apiUrl' => 'https://app.neilpatel.com/api/keyword_questions?keyword=resort%20in%20batangas',
            'body' => self::ideas(3, 3),
        ])->assertOk();
        $this->assertSame(5, SeoUbItem::count());

        // the same look-up the next day replaces them
        $this->travel(1)->days();
        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => self::PAGE,
            'apiUrl' => 'https://app.neilpatel.com/api/keyword_suggestions?keyword=resort%20in%20batangas',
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
            'pageUrl' => self::PAGE, 'apiUrl' => 'https://app.neilpatel.com/api/users/me',
            'body' => json_encode(['email' => 'someone@example.test', 'list' => [['keyword' => 'x', 'volume' => 1]]]),
        ])->assertOk()->assertJsonPath('data', null);
        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => 'https://www.google.com/search?q=x', 'apiUrl' => 'https://www.google.com/x', 'body' => self::ideas(2),
        ])->assertStatus(422);
        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => self::PAGE, 'apiUrl' => 'https://app.neilpatel.com/api/flags', 'body' => json_encode(['darkMode' => true]),
        ])->assertOk()->assertJsonPath('data', null);
        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => self::PAGE, 'apiUrl' => 'https://app.neilpatel.com/api/x', 'body' => 'not json',
        ])->assertOk()->assertJsonPath('data', null);

        $this->assertSame(0, SeoUbCapture::count());
        $this->assertSame(0, SeoUbItem::count());
    }

    public function test_queued_look_ups_go_out_one_at_a_time_with_a_calm_gap_and_end_done_or_failed(): void
    {
        $token = $this->token();
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://touristguide.ph');

        $this->actingAs($admin)->postJson('/seo-research-queue', ['kind' => 'keyword_ideas', 'query' => 'resort in batangas', 'siteId' => $site->id])->assertOk();
        $this->actingAs($admin)->postJson('/seo-research-queue', ['kind' => 'keyword_ideas', 'query' => 'resort in batangas', 'siteId' => $site->id])
            ->assertOk()->assertJsonPath('message', 'That look-up is already waiting.');
        $this->actingAs($admin)->postJson('/seo-research-queue', ['kind' => 'competitors', 'siteId' => $site->id])->assertOk();
        $this->actingAs($admin)->postJson('/seo-research-queue', ['kind' => 'competitors', 'query' => 'nope'])->assertStatus(422);
        $this->assertSame(2, SeoExtJob::count());

        $job = $this->ext($token)->getJson('/api/seo-ext/v1/next')->assertOk()->json('data.job');
        $this->assertSame('keyword_ideas', $job['kind']);
        $this->assertStringStartsWith('https://app.neilpatel.com/en/ubersuggest/keyword_ideas?keyword=resort%20in%20batangas', $job['url']);

        // one at a time
        $this->ext($token)->getJson('/api/seo-ext/v1/next')->assertJsonPath('data.job', null);

        // the job's tab sends its data, then says it is done
        $this->ext($token)->postJson('/api/seo-ext/v1/capture', [
            'pageUrl' => $job['url'], 'apiUrl' => 'https://app.neilpatel.com/api/anything', 'body' => self::ideas(4), 'jobId' => $job['id'],
        ])->assertOk()->assertJsonPath('data.rows', 4);
        $this->ext($token)->postJson('/api/seo-ext/v1/done', ['jobId' => $job['id'], 'ok' => true])->assertOk();
        $j = SeoExtJob::find($job['id']);
        $this->assertSame(SeoExtJob::DONE, $j->status);
        $this->assertSame(4, (int) $j->captured);
        $this->assertSame($site->id, (int) SeoUbItem::value('siteId'));

        // a calm gap before the next one
        $this->ext($token)->getJson('/api/seo-ext/v1/next')->assertJsonPath('data.job', null);
        $this->travel(80)->seconds();
        $next = $this->ext($token)->getJson('/api/seo-ext/v1/next')->json('data.job');
        $this->assertSame('competitors', $next['kind']);
        $this->assertSame('touristguide.ph', $next['query']);

        // "done" with nothing read is a failure, never a success
        $this->ext($token)->postJson('/api/seo-ext/v1/done', ['jobId' => $next['id'], 'ok' => true])->assertOk();
        $this->assertSame(SeoExtJob::FAILED, SeoExtJob::find($next['id'])->status);
    }

    public function test_a_look_up_never_answered_is_given_up_by_the_worker_and_jobs_can_be_paused(): void
    {
        $token = $this->token();
        $this->actingAs($this->admin())->postJson('/seo-research-queue', ['kind' => 'keyword_ideas', 'query' => 'hotels in baguio'])->assertOk();
        $job = $this->ext($token)->getJson('/api/seo-ext/v1/next')->json('data.job');

        $this->travel(11)->minutes();
        $this->artisan('seo:work')->assertExitCode(0);
        $j = SeoExtJob::find($job['id']);
        $this->assertSame(SeoExtJob::FAILED, $j->status);
        $this->assertSame('The extension did not send anything back.', $j->error);

        // look-ups paused in Settings: the extension gets none
        $this->actingAs($this->admin())->postJson('/seo-research-queue', ['kind' => 'keyword_ideas', 'query' => 'beach in zambales'])->assertOk();
        $s = SeoSetting::for($this->admin()->id);
        $s->update(['extJobsOn' => false]);
        $this->ext($token)->getJson('/api/seo-ext/v1/next')->assertJsonPath('data.job', null);
        $this->ext($token)->getJson('/api/seo-ext/v1/ping')->assertJsonPath('data.jobsOn', false);
    }
}
