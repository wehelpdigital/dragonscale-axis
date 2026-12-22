<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoFixLog;
use App\Modules\SeoManager\Models\SeoIndexCheck;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\AutoApprove;
use App\Modules\SeoManager\Services\Autopilot;
use App\Modules\SeoManager\Services\Growth\GrowthPlanner;
use App\Modules\SeoManager\Services\IndexWatch;
use App\Modules\SeoManager\Services\Plans\Learned;
use App\Modules\SeoManager\Services\Plans\PlanMaker;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * The autopilot (2026-12-23; the user: "we want the seo manager to do its own things regularly to make sure
 * everything is good and seo is improved overtime. to create more and more contents"): the AI's titles and
 * descriptions go on the pages DS AXIS keeps by themselves, new batches are ready for the desktop app, the pages
 * DS AXIS put up are asked of Google until it has them, the plan and the article planner are told what earlier
 * work did, and the dashboard says what runs by itself and what stops it.
 */
class AutopilotTest extends SeoTestCase
{
    private const BASE = 'https://anee.io';

    /** What Google's URL Inspection says, by address: [verdict, coverage] or an HTTP status. */
    private array $google = [];
    private array $gscRows = [];

    protected function setUp(): void
    {
        parent::setUp();
        IndexWatch::forget();
        AutoApprove::forget();
        Http::fake(function (Request $r) {
            $u = $r->url();
            if (str_contains($u, 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]);
            }
            if (str_contains($u, 'urlInspection/index:inspect')) {
                $x = $this->google[$r['inspectionUrl']] ?? ['NEUTRAL', 'URL is unknown to Google'];
                if (is_int($x)) {
                    return Http::response(['error' => ['code' => $x, 'message' => $x === 429 ? 'Quota exceeded.' : 'User does not have sufficient permission for site.']], $x);
                }

                return Http::response(['inspectionResult' => ['inspectionResultLink' => 'https://search.google.com/search-console/inspect?id=' . rawurlencode($r['inspectionUrl']),
                    'indexStatusResult' => ['verdict' => $x[0], 'coverageState' => $x[1], 'lastCrawlTime' => $x[0] === 'PASS' ? '2026-12-16T03:00:00Z' : null]]]);
            }
            if (str_contains($u, 'searchAnalytics/query')) {
                return Http::response(['rows' => ($this->gscRows[implode(',', $r['dimensions'] ?? [])] ?? [])]);
            }

            return Http::response('Not found', 404);
        });
    }

    private function aneePage(string $slug, string $title): int
    {
        return DB::table('as_site_pages')->insertGetId(['section' => 'crops', 'slug' => $slug, 'title' => ucfirst($slug), 'metaTitle' => $title, 'metaDescription' => null,
            'deleteStatus' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function proposal(SeoSite $site, string $slug, string $value, array $over = []): SeoIssue
    {
        static $n = 0;

        return SeoIssue::create(array_merge([
            'usersId' => $site->usersId, 'siteId' => $site->id, 'fingerprint' => 'auto' . ++$n, 'code' => 'title_long', 'category' => 'content', 'severity' => 'medium',
            'title' => 'Title too long', 'detail' => 'Google cuts it.', 'url' => self::BASE . '/crops/' . $slug, 'status' => SeoIssue::OPEN,
            'fixType' => 'auto', 'fixer' => 'anee.as_site_pages', 'fixField' => 'title', 'currentValue' => 'An old title that Google cuts off because it is far too long to show',
            'proposedValue' => $value, 'proposedBy' => 'ai', 'delete_status' => 'active',
        ], $over));
    }

    // ------------------------------------------------------------------ titles and descriptions by themselves

    public function test_the_ais_titles_go_on_the_pages_ds_axis_keeps_by_themselves_and_carefully(): void
    {
        $admin = $this->admin();
        $site = $this->site('anee', self::BASE);
        $this->assertTrue((bool) SeoSetting::for($admin->id)->autoApprove, 'on unless the admin turns it off');
        $row = $this->aneePage('palay', 'An old title that Google cuts off because it is far too long to show');
        foreach (['mais', 'kamote', 'sili', 'okra'] as $slug) {
            $this->aneePage($slug, 'An old title that Google cuts off because it is far too long to show');
        }
        $good = $this->proposal($site, 'palay', 'Palay: how to grow rice, step by step');
        $batch = SeoPlanBatch::create(['usersId' => $admin->id, 'businessKey' => 'anee', 'planId' => 1, 'number' => 1, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
        $thing = SeoPlanItem::create(['usersId' => $admin->id, 'planId' => 1, 'batchId' => $batch->id, 'siteId' => $site->id, 'itemOrder' => 1, 'title' => 'Shorten the page title of /crops/palay',
            'area' => 'search', 'what' => 'Shorten it.', 'issueIds' => [$good->id], 'checkRule' => ['type' => 'problem', 'value' => null], 'status' => SeoPlanItem::TODO, 'delete_status' => 'active']);
        $byRule = $this->proposal($site, 'mais', 'Mais: how to grow corn, step by step', ['proposedBy' => 'rule']);
        $tooLong = $this->proposal($site, 'kamote', str_repeat('Kamote, the sweet potato every farm should grow ', 3));
        $tooShort = $this->proposal($site, 'sili', 'Sili');
        $byHand = $this->proposal($site, 'okra', 'Okra: how to grow it in the dry season', ['fixType' => 'manual']);

        $this->artisan('seo:work')->assertExitCode(0);

        $this->assertSame('Palay: how to grow rice, step by step', DB::table('as_site_pages')->where('id', $row)->value('metaTitle'));
        $log = SeoFixLog::where('issueId', $good->id)->sole();
        $this->assertSame([AutoApprove::WHO, 'An old title that Google cuts off because it is far too long to show'], [$log->appliedBy, $log->before]);
        $this->assertSame(SeoIssue::APPLIED, $good->refresh()->status);
        $this->assertSame([SeoPlanItem::DONE, 'DS AXIS by itself (Settings > Checks: titles and descriptions)'], [$thing->refresh()->status, $thing->doneBy]);
        foreach ([$byRule, $tooLong, $tooShort, $byHand] as $i) {
            $this->assertSame(SeoIssue::OPEN, $i->refresh()->status, $i->proposedValue);
        }
        $this->assertStringContainsString('characters', AutoApprove::why($tooLong));

        // the admin undoes it: it stays undone, also when a check proposes again
        $this->actingAs($admin)->postJson('/seo-fixes-undo', ['id' => $log->id])->assertOk();
        $good->refresh()->update(['proposedValue' => 'Palay: the rice growing guide for farmers', 'proposedBy' => 'ai']);
        $this->assertStringContainsString('undone', AutoApprove::why($good));
        $this->assertSame(0, AutoApprove::work());
        $this->assertSame(SeoIssue::OPEN, $good->refresh()->status);

        // never the same page field twice in four weeks, at most ten pages of a site a day
        $other = $this->proposal($site, 'mais', 'Mais: the corn growing guide for farmers', ['fixField' => 'title']);
        SeoFixLog::create(['usersId' => $admin->id, 'siteId' => $site->id, 'issueId' => 999, 'fixer' => 'anee', 'target' => ['url' => self::BASE . '/crops/mais', 'field' => 'title'],
            'before' => 'a', 'after' => 'b', 'appliedBy' => 'Test Admin', 'appliedAt' => Carbon::now()->subDays(5)]);
        $this->assertStringContainsString('less than 28 days', AutoApprove::why($other));
        $fresh = $this->proposal($site, 'sili', 'Sili: how to grow chili in pots and fields', ['fixField' => 'title']);
        $this->assertNull(AutoApprove::why($fresh));
        foreach (range(1, AutoApprove::PER_SITE_DAY) as $n) {
            SeoFixLog::create(['usersId' => $admin->id, 'siteId' => $site->id, 'issueId' => 1000 + $n, 'fixer' => 'anee', 'target' => ['url' => self::BASE . '/x' . $n, 'field' => 'title'],
                'before' => 'a', 'after' => 'b', 'appliedBy' => AutoApprove::WHO, 'appliedAt' => Carbon::now()->subHour()]);
        }
        $this->assertStringContainsString('today already', AutoApprove::why($fresh));

        // switched off in Settings: nothing goes by itself
        $this->actingAs($admin)->postJson('/seo-settings-options', ['crawlLimit' => 30, 'dailyAnalyze' => 1, 'autoResearch' => 1, 'researchDays' => 7, 'autoApprove' => 0])->assertOk()
            ->assertJsonPath('data.options.autoApprove', false);
        SeoFixLog::where('appliedBy', AutoApprove::WHO)->delete();
        $this->assertSame(0, AutoApprove::work());
        $this->assertSame(SeoIssue::OPEN, $fresh->refresh()->status);
    }

    // ------------------------------------------------------------------ ready for the desktop app

    public function test_new_batches_are_ready_when_something_takes_them_and_the_migration_switches_it_on(): void
    {
        $admin = $this->admin();
        $s = SeoSetting::for($admin->id);
        $this->assertTrue((bool) $s->readyNew, 'on for a new admin');
        $this->assertFalse((bool) PlanMaker::newBatch($admin->id, 'anee', 0)->readyToFix, 'no desktop app yet: a ready batch would never be replaced, so it is not');
        $this->assertTrue((bool) PlanMaker::newBatch($admin->id, 'anee', 0, true)->readyToFix, 'what DS AXIS does itself (anee.io and TouristGuide.ph articles) needs no app');
        $s->issueAppToken();
        $this->assertSame([true, 'automatic (Settings)'], [(bool) ($b = PlanMaker::newBatch($admin->id, 'anee', 0))->readyToFix, $b->readyBy]);

        // the migration: on for everyone, and the content growth's waiting batches go
        $s->update(['readyNew' => false]);
        $waiting = SeoPlanBatch::create(['usersId' => $admin->id, 'businessKey' => 'anee', 'planId' => 0, 'number' => 9, 'status' => SeoPlanBatch::OPEN, 'madeBy' => 'DS AXIS content growth', 'delete_status' => 'active']);
        $mine = SeoPlanBatch::create(['usersId' => $admin->id, 'businessKey' => 'anee', 'planId' => 1, 'number' => 10, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
        $m = require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_23_400000_seo_manager_autopilot.php');
        $m->down();
        $this->assertFalse(Schema::hasTable('seo_index_checks'));
        $this->assertFalse(Schema::hasColumn('seo_settings', 'autoApprove'));
        $m->up();
        $this->assertTrue(Schema::hasTable('seo_index_checks'));
        $this->assertTrue((bool) $s->refresh()->readyNew);
        $this->assertTrue((bool) $s->autoApprove);
        $this->assertSame([true, 'automatic (autopilot)'], [(bool) $waiting->refresh()->readyToFix, $waiting->readyBy]);
        $this->assertFalse((bool) $mine->refresh()->readyToFix, 'an analysis\'s batch waits for the next analysis, which writes it ready');
        $m->up();
    }

    // ------------------------------------------------------------------ is it on Google?

    public function test_the_pages_ds_axis_put_up_are_asked_of_google_until_it_has_them(): void
    {
        $admin = $this->admin();
        $this->withGoogle();
        $site = $this->site('anee', self::BASE, ['gscProperty' => 'sc-domain:anee.io']);
        $old = SeoContent::create(['usersId' => $admin->id, 'siteId' => $site->id, 'status' => SeoContent::PUBLISHED, 'format' => 'anee', 'focusKeyword' => 'rice pest', 'title' => 'Rice pests',
            'target' => self::BASE . '/blog/rice-pest', 'publishedAt' => Carbon::now()->subDays(12), 'delete_status' => 'active']);
        $new = SeoPageChange::create(['usersId' => $admin->id, 'siteId' => $site->id, 'store' => 'anee', 'pageId' => 5, 'url' => self::BASE . '/crops/okra', 'title' => 'Okra', 'isNew' => true,
            'after' => '{}', 'appliedBy' => 'Test Admin', 'appliedAt' => Carbon::now()->subDays(3), 'delete_status' => 'active']);
        SeoPageChange::create(['usersId' => $admin->id, 'siteId' => $site->id, 'store' => 'anee', 'pageId' => 6, 'url' => 'https://elsewhere.example/x', 'title' => 'Not ours', 'isNew' => true,
            'after' => '{}', 'appliedBy' => 'Test Admin', 'appliedAt' => Carbon::now()->subDays(3), 'delete_status' => 'active']);
        $young = SeoContent::create(['usersId' => $admin->id, 'siteId' => $site->id, 'status' => SeoContent::PUBLISHED, 'format' => 'anee', 'focusKeyword' => 'corn', 'title' => 'Corn',
            'target' => self::BASE . '/blog/corn', 'publishedAt' => Carbon::now(), 'delete_status' => 'active']);
        $this->google = [self::BASE . '/blog/rice-pest' => ['NEUTRAL', 'Discovered - currently not indexed'], self::BASE . '/crops/okra' => ['PASS', 'Submitted and indexed']];

        $this->assertSame(3, IndexWatch::collect(), 'another website\'s address is not watched');
        $this->assertSame(0, IndexWatch::collect(), 'once each');
        $this->artisan('seo:work')->assertExitCode(0);

        $pest = SeoIndexCheck::where('url', self::BASE . '/blog/rice-pest')->sole();
        $this->assertSame([SeoIndexCheck::NOT_INDEXED, 'Discovered - currently not indexed', 'article'], [$pest->state, $pest->coverage, $pest->source]);
        $this->assertSame(Carbon::now()->addDays(IndexWatch::AGAIN_DAYS)->toDateTimeString(), $pest->nextAt->toDateTimeString());
        $okra = SeoIndexCheck::where('url', self::BASE . '/crops/okra')->sole();
        $this->assertSame([SeoIndexCheck::INDEXED, null], [$okra->state, $okra->nextAt], 'Google has it: not asked again');
        $corn = SeoIndexCheck::where('url', self::BASE . '/blog/corn')->sole();
        $this->assertSame([SeoIndexCheck::WAITING, null], [$corn->state, $corn->inspectedAt], 'asked two days after it went up');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'index:inspect') && $r['siteUrl'] === 'sc-domain:anee.io');

        // a new page Google does not have after ten days is a problem of the check, and so a thing in the plan
        $problems = IndexWatch::problems($site);
        $this->assertSame([self::BASE . '/blog/rice-pest'], array_map(fn ($c) => $c->url, $problems));
        $this->assertSame('index', Analyzer::SOURCE['not_indexed']);
        $this->assertArrayHasKey('not_indexed', Analyzer::HOW);

        // the busiest pages are watched too; Google dropping one is a problem at once
        IndexWatch::watchTop($site, [self::BASE . '/', self::BASE . '/crops/okra', 'not an address']);
        $home = SeoIndexCheck::where('url', self::BASE . '/')->sole();
        $this->assertSame('top', $home->source);
        $this->assertSame('page', SeoIndexCheck::where('url', self::BASE . '/crops/okra')->value('source'), 'a page DS AXIS wrote stays one');
        $this->google[self::BASE . '/'] = ['FAIL', 'Excluded by \'noindex\' tag'];
        IndexWatch::work();
        $this->assertContains(self::BASE . '/', array_map(fn ($c) => $c->url, IndexWatch::problems($site)));

        // Google has it now: the thing in the plan is seen done
        $this->google[self::BASE . '/blog/rice-pest'] = ['PASS', 'Submitted and indexed'];
        $pest->update(['nextAt' => Carbon::now()]);
        IndexWatch::work();
        $this->assertSame(SeoIndexCheck::INDEXED, $pest->refresh()->state);
        $this->assertSame([self::BASE . '/'], array_map(fn ($c) => $c->url, IndexWatch::problems($site)));

        // Google says no: that site's others wait, with what to do
        $this->google[self::BASE . '/blog/corn'] = 403;
        $corn->update(['nextAt' => Carbon::now()]);
        IndexWatch::work();
        $this->assertStringContainsString('Users and permissions', (string) $corn->refresh()->note);
        $this->assertSame(Carbon::now()->addDay()->toDateTimeString(), $corn->nextAt->toDateTimeString());

        $this->assertTrue(IndexWatch::inProperty('https://anee.io/', self::BASE . '/blog/x'));
        $this->assertTrue(IndexWatch::inProperty('sc-domain:anee.io', 'https://www.anee.io/x'));
        $this->assertFalse(IndexWatch::inProperty('https://anee.io/blog/', self::BASE . '/crops/x'));
        $this->assertSame(['watched' => 4, 'indexed' => 2, 'not' => 1, 'waiting' => 1], array_slice(IndexWatch::counts([$site->id]), 0, 4));
    }

    // ------------------------------------------------------------------ what earlier work did

    public function test_the_plan_and_the_article_planner_are_told_what_earlier_work_did(): void
    {
        $admin = $this->admin();
        $this->withGoogle();
        $site = $this->site('anee', self::BASE, ['gscProperty' => 'sc-domain:anee.io']);

        // a title DS AXIS changed 40 days ago: clicks went up after it
        $issue = SeoIssue::create(['usersId' => $admin->id, 'siteId' => $site->id, 'fingerprint' => 'x1', 'code' => 'low_ctr', 'category' => 'search', 'severity' => 'medium',
            'title' => 'Few clicks for its place on Google', 'detail' => 'x', 'url' => self::BASE . '/crops/palay', 'status' => SeoIssue::APPLIED, 'fixType' => 'auto', 'delete_status' => 'active']);
        $fixed = Carbon::now('Asia/Manila')->subDays(40)->startOfDay()->addHours(10);
        SeoFixLog::create(['usersId' => $admin->id, 'siteId' => $site->id, 'issueId' => $issue->id, 'fixer' => 'anee', 'target' => ['url' => self::BASE . '/crops/palay', 'field' => 'title'],
            'before' => 'a', 'after' => 'b', 'appliedBy' => AutoApprove::WHO, 'appliedAt' => $fixed]);
        $rows = [];
        for ($d = $fixed->copy()->subDays(28); $d->lt($fixed->copy()->addDays(28)); $d->addDay()) {
            $after = $d->gt($fixed);
            $rows[] = ['keys' => [self::BASE . '/crops/palay', $d->toDateString()], 'clicks' => $after ? 6 : 2, 'impressions' => 100, 'ctr' => 0.04, 'position' => $after ? 5.0 : 7.0];
        }
        $this->gscRows['page,date'] = $rows;

        // an earlier batch, done, with what was recorded after it
        $b = SeoPlanBatch::create(['usersId' => $admin->id, 'businessKey' => 'anee', 'planId' => 1, 'number' => 3, 'status' => SeoPlanBatch::DONE, 'doneAt' => Carbon::now()->subDays(20),
            'records' => [['day' => 14, 'sites' => [$site->id => ['verdict' => 'better', 'changes' => ['clicks' => 18.5, 'sessions' => 9.0, 'keyEvents' => null]]]]], 'delete_status' => 'active']);
        SeoPlanItem::create(['usersId' => $admin->id, 'planId' => 1, 'batchId' => $b->id, 'siteId' => $site->id, 'itemOrder' => 1, 'title' => 'Answer "when to plant rice" on the rice page',
            'area' => 'content', 'what' => 'x', 'checkRule' => ['type' => 'none', 'value' => null], 'status' => SeoPlanItem::DONE, 'doneAt' => Carbon::now()->subDays(21), 'delete_status' => 'active']);

        $l = Learned::forPlan($site);
        $this->assertSame('/crops/palay', $l['pagesChanged'][0]['page']);
        $this->assertSame('more clicks or a better place on Google', $l['pagesChanged'][0]['result']);
        $this->assertSame(['Few clicks for its place on Google'], $l['pagesChanged'][0]['whatWasDone']);
        $this->assertSame([3, 1, 'better', '18.5%'], [$l['earlierBatches'][0]['batch'], $l['earlierBatches'][0]['thingsDone'], $l['earlierBatches'][0]['after']['result'], $l['earlierBatches'][0]['after']['clicksChange']]);
        $this->assertStringContainsString('whatEarlierWorkDid', (new \ReflectionClassConstant(PlanMaker::class, 'SYSTEM'))->getValue());

        // the articles: Google's numbers for the older ones, "too new" for this week's, and whether Google has them
        SeoContent::create(['usersId' => $admin->id, 'siteId' => $site->id, 'status' => SeoContent::PUBLISHED, 'format' => 'anee', 'focusKeyword' => 'rice pest', 'title' => 'Rice pests',
            'target' => self::BASE . '/blog/rice-pest', 'publishedAt' => Carbon::now()->subDays(30), 'delete_status' => 'active']);
        SeoContent::create(['usersId' => $admin->id, 'siteId' => $site->id, 'status' => SeoContent::PUBLISHED, 'format' => 'anee', 'focusKeyword' => 'corn', 'title' => 'Corn',
            'target' => self::BASE . '/blog/corn', 'publishedAt' => Carbon::now()->subDays(2), 'delete_status' => 'active']);
        SeoContent::create(['usersId' => $admin->id, 'siteId' => $site->id, 'status' => SeoContent::IDEA, 'format' => 'anee', 'focusKeyword' => 'okra', 'delete_status' => 'active']);
        $this->gscRows['page'] = [['keys' => [self::BASE . '/blog/rice-pest'], 'clicks' => 12, 'impressions' => 640, 'ctr' => 0.019, 'position' => 9.4]];
        IndexWatch::watch($site, self::BASE . '/blog/rice-pest', 'article', 1, Carbon::now()->subDays(30));
        SeoIndexCheck::where('url', self::BASE . '/blog/rice-pest')->update(['state' => SeoIndexCheck::INDEXED]);

        $a = collect(Learned::articles($site))->keyBy('page');
        $this->assertSame(['seen' => 640, 'clicks' => 12, 'place' => 9.4], $a['/blog/rice-pest']['last28Days']);
        $this->assertSame('yes', $a['/blog/rice-pest']['onGoogle']);
        $this->assertSame('too new to tell', $a['/blog/corn']['last28Days']);
        $this->assertCount(2, $a, 'only what went up');
        $this->assertStringContainsString('howOurArticlesDo', GrowthPlanner::SYSTEM);
    }

    // ------------------------------------------------------------------ the dashboard

    public function test_the_dashboard_says_what_runs_by_itself_and_what_stops_it(): void
    {
        $admin = $this->admin();
        $this->site('anee', self::BASE);

        $st = Autopilot::status($admin->id);
        $jobs = collect($st['jobs'])->keyBy('key');
        foreach (['ai', 'check', 'plan', 'titles', 'accounts', 'app', 'growth', 'index', 'looks'] as $k) {
            $this->assertTrue($jobs->has($k), $k);
        }
        $this->assertSame('needs', $jobs['ai']['state'], 'no Claude key');
        $this->assertSame('needs', $jobs['check']['state'], 'no Google key');
        $this->assertSame('needs', $jobs['app']['state'], 'the desktop app is not set up');
        $this->assertSame('on', $jobs['titles']['state']);
        $this->assertGreaterThanOrEqual(4, $st['needs']);

        $this->withClaude();
        $this->withGoogle();
        $s = SeoSetting::for($admin->id);
        $s->issueAppToken();
        $s->forceFill(['appSeenAt' => Carbon::now()->subDays(6)])->save();
        $jobs = collect(Autopilot::status($admin->id)['jobs'])->keyBy('key');
        $this->assertFalse($jobs->has('ai'));
        $this->assertSame('on', $jobs['check']['state']);
        $this->assertSame('needs', $jobs['app']['state']);
        $this->assertStringContainsString('is the computer on', $jobs['app']['note']);
        $s->forceFill(['appSeenAt' => Carbon::now()->subHour()])->save();
        $this->assertSame('on', collect(Autopilot::status($admin->id)['jobs'])->firstWhere('key', 'app')['state']);

        $this->actingAs($admin)->get('/seo-manager')->assertOk()->assertSee('What DS AXIS does by itself')->assertSee('Titles and descriptions')->assertSee('On Google?');
        $this->actingAs($admin)->get('/seo-settings')->assertOk()->assertSee('oAutoApprove', false);
    }
}
