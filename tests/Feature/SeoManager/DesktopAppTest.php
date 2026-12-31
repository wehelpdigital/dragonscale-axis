<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoAppRun;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPlan;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\AutoAnalyze;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\Plans\PlanResults;
use App\Modules\SeoManager\Services\Desktop\Schedule;
use App\Modules\SeoManager\Services\Desktop\SitemapPing;
use App\Modules\SeoManager\Services\Plans\PlanMaker;
use App\Modules\SeoManager\Support\SeoDesktop;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * The "DS AXIS Desktop" app's side in DS AXIS: the "Ready to be fixed" switch on a batch, the
 * connection code, the API the app asks (hello, start, approve, result, pushed, finish), the
 * schedule of the fixes and of the automatic analysis, and the sitemap sent to Google afterwards.
 * Test time: Friday 18 Dec 2026, 10:00 in Manila.
 */
class DesktopAppTest extends SeoTestCase
{
    private const PAGE = 'https://anee.io/crops/palay';

    private int $fp = 0;

    protected function setUp(): void
    {
        parent::setUp();
        DesktopApp::forget();
    }

    // ------------------------------------------------------------------ helpers

    private function issue(SeoSite $site, array $over = []): SeoIssue
    {
        return SeoIssue::create(array_merge([
            'usersId' => $site->usersId, 'siteId' => $site->id, 'fingerprint' => 'fp' . ++$this->fp, 'code' => 'missing_h1', 'category' => 'content', 'severity' => 'medium',
            'title' => 'No main heading', 'detail' => 'The page has no h1.', 'url' => $site->url . '/p' . $this->fp, 'status' => SeoIssue::OPEN, 'fixType' => 'manual', 'delete_status' => 'active',
        ], $over));
    }

    private function batch(SeoSite $site, int $number = 1, array $over = []): SeoPlanBatch
    {
        return SeoPlanBatch::create($over + ['usersId' => $site->usersId, 'businessKey' => $site->businessKey, 'planId' => 1, 'number' => $number, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
    }

    private function thing(SeoPlanBatch $b, SeoSite $site, array $over = []): SeoPlanItem
    {
        return SeoPlanItem::create($over + ['usersId' => $site->usersId, 'planId' => 1, 'batchId' => $b->id, 'siteId' => $site->id, 'itemOrder' => SeoPlanItem::count() + 1, 'title' => 'Do a thing', 'area' => 'content',
            'what' => 'Change it.', 'issueIds' => [], 'checkRule' => ['type' => 'none', 'value' => null], 'taskGroup' => 'pages', 'impact' => 'medium', 'effort' => 'small', 'writtenBy' => 'rule', 'status' => SeoPlanItem::TODO, 'delete_status' => 'active']);
    }

    private function aneePage(string $title = 'Palay'): int
    {
        return DB::table('as_site_pages')->insertGetId(['section' => 'crops', 'slug' => 'palay', 'title' => 'Palay', 'metaTitle' => $title, 'metaDescription' => null, 'deleteStatus' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A connection code made in Settings, and the key inside it. */
    private function pair(string $email = 'admin@example.test'): string
    {
        $code = $this->actingAs($this->admin($email))->postJson('/seo-app-key')->assertOk()->json('data.code');
        $this->assertStringStartsWith(SeoDesktop::CODE_PREFIX, $code);
        $json = json_decode(base64_decode(strtr(substr($code, strlen(SeoDesktop::CODE_PREFIX)), '-_', '+/')), true);
        $this->assertSame(rtrim(url('/'), '/'), $json['u']);
        $this->assertMatchesRegularExpression('/^seoapp_[A-Za-z0-9]{40}$/', $json['k']);

        return $json['k'];
    }

    private function api(string $token, string $what, array $data = [], string $machine = 'OFFICE-PC')
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'X-App-Version' => '1.0.0', 'X-App-Machine' => $machine])->postJson('/api/seo-app/v1/' . $what, $data);
    }

    /** anee.io with: a text thing DS AXIS changes itself, a code thing, a link to ask for, a setup. */
    private function work(): array
    {
        $site = $this->site('anee', 'https://anee.io');
        $this->aneePage('Palay');
        $b = $this->batch($site, 1, ['readyToFix' => true, 'readyAt' => Carbon::now(), 'readyBy' => 'Test Admin']);
        $title = $this->issue($site, ['code' => 'title_short', 'title' => 'Title too short', 'url' => self::PAGE, 'fixType' => 'auto', 'fixField' => 'title', 'fixer' => 'anee.as_site_pages', 'currentValue' => 'Palay']);
        $h1 = $this->issue($site, ['url' => 'https://anee.io/crops/mais']);

        return [
            'site' => $site, 'batch' => $b, 'title' => $title, 'h1' => $h1,
            'text' => $this->thing($b, $site, ['title' => 'A better title for palay', 'issueIds' => [$title->id], 'url' => self::PAGE, 'taskGroup' => 'titles', 'aiNote' => 'Write it in Taglish.']),
            'code' => $this->thing($b, $site, ['title' => 'Give mais a heading', 'issueIds' => [$h1->id], 'url' => 'https://anee.io/crops/mais', 'aiNote' => 'Use the word "mais".']),
            'link' => $this->thing($b, $site, ['title' => 'Ask a farm blog for a link', 'checkRule' => ['type' => 'link_from', 'value' => 'farmblog.ph'], 'taskGroup' => 'links']),
            'setup' => $this->thing($b, $site, ['title' => 'Connect Google Analytics', 'checkRule' => ['type' => 'ga_connected', 'value' => null], 'taskGroup' => 'setup']),
        ];
    }

    // ------------------------------------------------------------------ the schedule

    public function test_the_schedule_says_when_a_run_is_due_also_after_a_missed_day(): void
    {
        $fri = Carbon::parse('2026-12-18 10:00', 'Asia/Manila');
        $this->assertSame([2, 5], Schedule::days('5, 2, 9, x, 2', []));
        $this->assertSame([1], Schedule::days('', [1]));
        $this->assertSame('09:05', Schedule::time('9:05', '10:00'));
        $this->assertSame('10:00', Schedule::time('25:00', '10:00'));
        $this->assertSame('Tuesday and Friday at 10:00', Schedule::label([2, 5], '10:00'));
        $this->assertSame('Monday, Wednesday and Friday at 06:00', Schedule::label([1, 3, 5], '06:00'));
        $this->assertSame('Every day at 07:30', Schedule::label([1, 2, 3, 4, 5, 6, 7], '07:30'));

        $this->assertSame('2026-12-18 10:00', Schedule::last([2, 5], '10:00', $fri)->format('Y-m-d H:i'), 'now is a planned moment');
        $this->assertSame('2026-12-15 10:00', Schedule::last([2, 5], '10:00', $fri->copy()->subMinute())->format('Y-m-d H:i'));
        $this->assertSame('2026-12-22 10:00', Schedule::next([2, 5], '10:00', $fri)->format('Y-m-d H:i'));
        $this->assertSame('Tue 22 Dec, 10:00', Schedule::when(Schedule::next([2, 5], '10:00', $fri)));

        $this->assertTrue(Schedule::due([2, 5], '10:00', $fri->copy()->subDays(3), $fri), 'the last run was Tuesday: Friday 10:00 is due');
        $this->assertFalse(Schedule::due([2, 5], '10:00', $fri, $fri->copy()->addHours(5)), 'it ran at 10:00 already');
        // the computer was off on Tuesday and Friday: on Saturday it runs once
        $sat = $fri->copy()->addDay()->setTime(8, 0);
        $this->assertTrue(Schedule::due([2, 5], '10:00', $fri->copy()->subDays(5), $sat));
        $this->assertFalse(Schedule::due([2, 5], '10:00', $sat, $sat->copy()->addHour()));
        $this->assertFalse(Schedule::due([], '10:00', null, $fri));
    }

    // ------------------------------------------------------------------ the connection

    public function test_a_connection_code_opens_the_api_and_hello_keeps_the_folders(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $other = $this->site('tg', 'https://touristguide.ph', ['usersId' => $this->admin('other@example.test')->id]);
        $this->api('seoapp_' . str_repeat('x', 40), 'hello')->assertStatus(401);

        $token = $this->pair();
        $s = SeoSetting::for($this->admin()->id);
        $this->assertSame(hash('sha256', $token), $s->appTokenHash);
        $this->assertNotContains($token, $s->toArray(), 'the key itself is never kept');

        $d = $this->api($token, 'hello', ['folders' => [$site->id, $other->id, 'x']])->assertOk()->json('data');
        $this->assertSame([$site->id], SeoSetting::for($this->admin()->id)->appSites, 'only the admin\'s own websites');
        $this->assertSame([[$site->id, 'https://anee.io']], array_map(fn ($x) => [$x['id'], $x['url']], $d['sites']));
        $this->assertFalse($d['fix']['due'], 'just connected: the planned moment of now is not a missed one');
        $this->assertTrue($d['fix']['on']);
        $this->assertSame('Tuesday and Friday at 10:00', $d['fix']['label']);
        $this->assertSame('Test Admin', $d['account']);
        $s->refresh();
        $this->assertSame(['1.0.0', 'OFFICE-PC'], [$s->appVersion, $s->appMachine]);
        $this->assertTrue($s->appStatus()['online']);

        // Tuesday 10:01: due. Fix now: due too, and "now"
        $this->travelTo(Carbon::parse('2026-12-22 10:01', 'Asia/Manila'));
        $this->assertTrue($this->api($token, 'hello')->json('data.fix.due'));
        $this->actingAs($this->admin())->postJson('/seo-app-now')->assertOk();
        $this->assertTrue($this->api($token, 'hello')->json('data.fix.now'));

        // a new code: the old one stops working
        $new = $this->pair();
        $this->api($token, 'hello')->assertStatus(401);
        $this->api($new, 'hello')->assertOk();
    }

    // ------------------------------------------------------------------ a run

    public function test_a_run_gets_the_ready_batches_only_with_the_notes_and_marks_what_needs_a_person(): void
    {
        $w = $this->work();
        $notReady = $this->batch($w['site'], 2);
        $this->thing($notReady, $w['site'], ['title' => 'Not ready yet', 'issueIds' => [$this->issue($w['site'])->id]]);
        $token = $this->pair();

        $d = $this->api($token, 'start', ['trigger' => 'schedule'])->assertOk()->json('data');
        $this->assertSame('running', $d['status']);
        $this->assertSame(2, $d['person']);
        $this->assertCount(1, $d['sites']);
        $site = $d['sites'][0];
        $this->assertSame([$w['site']->id, 'https://anee.io/sitemap.xml'], [$site['id'], $site['sitemap']]);
        $this->assertSame([$w['text']->id], array_column($site['texts'], 'itemId'));
        $this->assertSame([$w['code']->id], array_column($site['code'], 'itemId'), 'the batch not switched ready is left alone');
        $text = $site['texts'][0];
        $this->assertSame('Write it in Taglish.', $text['ownerNote']);
        $this->assertSame([$w['title']->id, 'title', 'Palay'], [$text['issues'][0]['id'], $text['issues'][0]['field'], $text['issues'][0]['now']]);
        $code = $site['code'][0];
        $this->assertSame('Use the word "mais".', $code['ownerNote']);
        $this->assertStringContainsString('Give mais a heading', $code['brief']);
        $this->assertStringContainsString('Use the word "mais".', $code['brief']);

        $this->assertSame('person', $w['link']->refresh()->agentState);
        $this->assertStringContainsString('another website', $w['link']->agentNote);
        $this->assertSame('person', $w['setup']->refresh()->agentState);
        $this->assertSame(SeoPlanItem::TODO, $w['setup']->status);

        $run = SeoAppRun::find($d['runId']);
        $this->assertSame(['schedule', 'OFFICE-PC', '1.0.0', 2], [$run->trigger, $run->machine, $run->appVersion, $run->stats['person']]);

        // another computer cannot start one now; the same computer (the app was closed) takes over
        $this->api($token, 'start', [], 'LAPTOP')->assertStatus(409)->assertJsonPath('error.code', 'busy');
        $again = $this->api($token, 'start')->assertOk()->json('data');
        $this->assertSame(SeoAppRun::STOPPED, $run->refresh()->status);
        $this->assertSame([$w['code']->id], array_column($again['sites'][0]['code'], 'itemId'), 'what needs a person is not given again');

        // a run that stops telling is over after 30 minutes
        $this->travel(31)->minutes();
        $this->assertSame(1, DesktopApp::expire());
        $this->assertSame(SeoAppRun::STOPPED, SeoAppRun::find($again['runId'])->status);
    }

    public function test_with_nothing_ready_the_run_ends_at_once_and_says_why(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $this->thing($this->batch($site), $site);
        $d = $this->api($this->pair(), 'start')->assertOk()->json('data');
        $this->assertSame(['done', []], [$d['status'], $d['sites']]);
        $this->assertStringContainsString('Ready to be fixed', SeoAppRun::find($d['runId'])->log);
    }

    public function test_a_title_claude_wrote_changes_the_page_marks_the_thing_done_and_sends_the_sitemap(): void
    {
        $w = $this->work();
        $token = $this->pair();
        $runId = $this->api($token, 'start')->json('data.runId');

        $this->api($token, 'approve', ['runId' => $runId, 'issueId' => $w['title']->id, 'value' => ''])->assertStatus(422);
        $this->api($token, 'approve', ['runId' => $runId, 'issueId' => $w['title']->id, 'value' => 'Palay: gabay sa pagtatanim para sa bagong magsasaka'])
            ->assertOk()->assertJsonPath('data.applied', true);

        $this->assertSame('Palay: gabay sa pagtatanim para sa bagong magsasaka', DB::table('as_site_pages')->value('metaTitle'));
        $this->assertSame('DS AXIS desktop app (OFFICE-PC)', DB::table('as_site_pages')->value('editedBy'));
        $i = $w['text']->refresh();
        $this->assertSame([SeoPlanItem::DONE, 'DS AXIS desktop app', 'fixed'], [$i->status, $i->doneBy, $i->agentState]);
        $this->assertSame('2026-12-18 10:03', $w['site']->refresh()->sitemapDueAt->timezone('Asia/Manila')->format('Y-m-d H:i'));
        $this->assertSame(1, SeoAppRun::find($runId)->stats['texts']);

        // another admin's problem is not known
        $theirs = $this->issue($this->site('tg', 'https://touristguide.ph', ['usersId' => $this->admin('other@example.test')->id]));
        $this->api($token, 'approve', ['runId' => $runId, 'issueId' => $theirs->id, 'value' => 'x'])->assertStatus(422);
    }

    public function test_what_the_app_did_with_a_thing_in_the_code(): void
    {
        $w = $this->work();
        $token = $this->pair();
        $runId = $this->api($token, 'start')->json('data.runId');
        $code = $w['code'];

        $this->api($token, 'result', ['runId' => $runId, 'itemId' => $code->id, 'state' => 'fixed'])->assertStatus(422);
        $this->api($token, 'result', ['runId' => $runId, 'itemId' => $code->id, 'state' => 'nonsense'])->assertStatus(422);
        $this->api($token, 'result', ['runId' => $runId, 'itemId' => $code->id, 'state' => 'fixed', 'commit' => 'ABCDEF1234567', 'note' => 'Added an h1 to the mais page.'])->assertOk();
        $code->refresh();
        $this->assertSame([SeoPlanItem::DONE, 'fixed', 'abcdef1234567', 'Fixed by the desktop app: Added an h1 to the mais page.'], [$code->status, $code->agentState, $code->agentCommit, $code->note]);
        $this->assertSame('2026-12-18 10:15', $code->nextCheckAt->timezone('Asia/Manila')->format('Y-m-d H:i'), 'the first look waits for the site to go live');
        $this->assertSame(SeoIssue::DONE, $w['h1']->refresh()->status);

        $this->api($token, 'pushed', ['runId' => $runId, 'siteId' => $w['site']->id, 'commit' => 'abcdef1'])->assertOk()->assertJsonPath('data.sitemapAt', '2026-12-18 10:10');
        $this->api($token, 'pushed', ['runId' => $runId, 'siteId' => 99999])->assertStatus(404);

        // not possible: left out of the next runs until "Try again"
        $other = $this->thing($w['batch'], $w['site'], ['title' => 'Speed up the home page', 'issueIds' => [$this->issue($w['site'], ['code' => 'slow_mobile'])->id]]);
        $this->api($token, 'result', ['runId' => $runId, 'itemId' => $other->id, 'state' => 'not_possible', 'note' => 'The slowness is the host.'])->assertOk();
        $this->assertFalse(DesktopApp::wanted($other->refresh()));
        $d = $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee&batchId=' . $w['batch']->id)->assertOk()->json('data.items');
        $mine = collect($d)->firstWhere('id', $other->id);
        $this->assertSame(['not_possible', 'The slowness is the host.'], [$mine['agent']['state'], $mine['agent']['note']]);
        $this->actingAs($this->admin('other@example.test'))->postJson('/seo-plans-item', ['id' => $other->id, 'act' => 'agent-retry'])->assertStatus(404);
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $other->id, 'act' => 'agent-retry'])->assertOk();
        $this->assertTrue(DesktopApp::wanted($other->refresh()));
        $this->assertNull($other->agentState);
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $other->id, 'act' => 'agent-retry'])->assertStatus(422);

        // failed: tried again, three times
        foreach ([1, 2, 3] as $n) {
            $this->assertTrue(DesktopApp::wanted($other->refresh()), 'try ' . $n);
            $this->api($token, 'result', ['runId' => $runId, 'itemId' => $other->id, 'state' => 'failed', 'note' => 'Claude did not finish.'])->assertOk();
        }
        $this->assertSame(3, $other->refresh()->agentTries);
        $this->assertFalse(DesktopApp::wanted($other));

        // the site did not open after the push: the app took its change back, so the thing is to do again
        $this->api($token, 'result', ['runId' => $runId, 'itemId' => $code->id, 'state' => 'failed', 'note' => 'Taken back: the site did not open after it.'])->assertOk();
        $code->refresh();
        $this->assertSame([SeoPlanItem::TODO, 'failed', null, null, 1], [$code->status, $code->agentState, $code->agentCommit, $code->note, $code->agentTries]);
        $this->assertSame(SeoIssue::OPEN, $w['h1']->refresh()->status);
        $this->assertTrue(DesktopApp::wanted($code));

        // held: looked at again next run
        $held = $this->thing($w['batch'], $w['site'], ['title' => 'Rename the menu']);
        $this->api($token, 'result', ['runId' => $runId, 'itemId' => $held->id, 'state' => 'held', 'note' => 'Too big for one go.'])->assertOk();
        $this->assertTrue(DesktopApp::wanted($held->refresh()));

        $this->api($token, 'beat', ['runId' => $runId, 'lines' => ['anee.io: 1 fixed']])->assertOk();
        $r = $this->api($token, 'finish', ['runId' => $runId, 'status' => 'done', 'lines' => ['All done.']])->assertOk()->json('data');
        $this->assertSame(['done', 1, 1, 1, 4, 1], [$r['status'], $r['stats']['fixed'], $r['stats']['pushed'], $r['stats']['notPossible'], $r['stats']['failed'], $r['stats']['held']]);
        $log = SeoAppRun::find($runId)->log;
        $this->assertStringContainsString('anee.io: 1 fixed', $log);
        $this->assertStringContainsString('All done.', $log);
        $this->actingAs($this->admin())->getJson('/seo-app-run?id=' . $runId)->assertOk()->assertJsonPath('data.log', $log);
        $this->actingAs($this->admin('other@example.test'))->getJson('/seo-app-run?id=' . $runId)->assertStatus(404);
    }

    // ------------------------------------------------------------------ the switch

    public function test_the_ready_switch_on_a_batch_and_a_ready_batch_is_not_replaced(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $b = $this->batch($site);
        $this->thing($b, $site);
        $this->assertTrue(PlanMaker::replaceable($b));

        $r = $this->actingAs($this->admin())->postJson('/seo-plans-batch', ['id' => $b->id, 'act' => 'ready', 'on' => 1])->assertOk();
        $this->assertStringContainsString('Set up the desktop app in Settings', $r->json('message'));
        $b->refresh();
        $this->assertSame([true, 'Test Admin'], [$b->readyToFix, $b->readyBy]);
        $this->assertFalse(PlanMaker::replaceable($b), 'the desktop app works on it: a new analysis keeps it');
        $this->assertTrue($this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->json('data.batches.0.ready'));

        $this->pair();
        $this->assertStringContainsString('The desktop app fixes it on its next run (Tue 22 Dec, 10:00)', $this->actingAs($this->admin())->postJson('/seo-plans-batch', ['id' => $b->id, 'act' => 'ready', 'on' => 1])->json('message'));
        $this->actingAs($this->admin())->postJson('/seo-plans-batch', ['id' => $b->id, 'act' => 'ready', 'on' => 0])->assertOk();
        $this->assertSame([false, null], [$b->refresh()->readyToFix, $b->readyBy]);
        $this->assertTrue(PlanMaker::replaceable($b));

        $this->actingAs($this->admin('other@example.test'))->postJson('/seo-plans-batch', ['id' => $b->id, 'act' => 'ready', 'on' => 1])->assertStatus(404);
        $b->update(['status' => SeoPlanBatch::DONE, 'doneAt' => Carbon::now()]);
        $this->actingAs($this->admin())->postJson('/seo-plans-batch', ['id' => $b->id, 'act' => 'ready', 'on' => 1])->assertStatus(422);

        // "New batches are ready to be fixed by themselves" (on since the autopilot)
        SeoSetting::for($this->admin()->id)->update(['readyNew' => false]);
        $this->assertFalse(PlanMaker::newBatch($this->admin()->id, 'anee', 0)->fresh()->readyToFix);
        SeoSetting::for($this->admin()->id)->update(['readyNew' => true]);
        $new = PlanMaker::newBatch($this->admin()->id, 'anee', 0);
        $this->assertSame([true, 'automatic (Settings)'], [$new->readyToFix, $new->readyBy]);

        $page = $this->actingAs($this->admin())->get('/seo-plans?business=anee')->assertOk();
        $this->assertSame(true, $page->viewData('app')['paired']);
        $page->assertSee('href="' . route('seo.app.download') . '"', false);
        $this->assertStringStartsWith('MZ', file_get_contents($this->actingAs($this->admin())->get('/seo-app-download')->assertOk()->baseResponse->getFile()->getPathname()));
    }

    /** 2026-12-31: "when an action plan is created can we do the .exe fix automatically be triggered to run?" */
    public function test_a_batch_that_becomes_ready_starts_the_app_within_minutes(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $token = $this->pair();   // Friday 10:00, a day it fixes: just paired, so not due
        $uid = $this->admin()->id;
        $hello = fn () => $this->api($token, 'hello')->assertOk()->json('data.fix');
        $f = $hello();
        $this->assertSame([true, null, false, false], [$f['whenReady'], $f['readyBatch'], $f['now'], $f['due']]);
        $this->assertTrue($this->actingAs($this->admin())->getJson('/seo-app-status')->json('data.fixWhenReady'), 'on for everyone');

        // the analysis writes a batch, ready by itself: only what needs the admin in it, nothing for the app
        $this->travelTo(Carbon::parse('2026-12-18 10:30', 'Asia/Manila'));
        $b = PlanMaker::newBatch($uid, 'anee', 0);
        $this->assertTrue($b->readyToFix);
        $this->thing($b, $site, ['title' => 'Connect Google Analytics', 'checkRule' => ['type' => 'ga_connected', 'value' => null], 'taskGroup' => 'setup']);
        $this->travelTo(Carbon::parse('2026-12-18 10:40', 'Asia/Manila'));
        $this->assertNull($hello()['readyBatch']);

        // with work for the app: a few minutes for the rest of the analysis, and while one is still writing
        $b2 = PlanMaker::newBatch($uid, 'anee', 0);
        $this->thing($b2, $site, ['title' => 'Give mais a heading', 'issueIds' => [$this->issue($site)->id]]);
        $this->travelTo(Carbon::parse('2026-12-18 10:42', 'Asia/Manila'));
        $this->assertSame(['wait', false], [$hello()['readyBatch'], $hello()['now']]);
        $plan = SeoPlan::create(['usersId' => $uid, 'businessKey' => 'tg', 'status' => SeoPlan::ANALYZING, 'siteIds' => [], 'delete_status' => 'active']);
        $this->travelTo(Carbon::parse('2026-12-18 10:50', 'Asia/Manila'));
        $this->assertSame('wait', $hello()['readyBatch'], 'another company is still being written: one analysis, one run');
        $plan->update(['status' => SeoPlan::DONE]);
        $f = $hello();
        $this->assertSame(['go', true, false, false], [$f['readyBatch'], $f['now'], $f['asked'], $f['due']]);
        $this->actingAs($this->admin())->get('/seo-settings')->assertOk()->assertSee('Also as soon as a batch is ready');
        $this->assertSame('go', $this->actingAs($this->admin())->getJson('/seo-app-status')->json('data.fix.readyBatch'));

        // the app starts: the run says why, and it is not asked for again
        $run = $this->api($token, 'start', ['trigger' => 'now'])->assertOk()->json('data');
        $this->assertSame('ready', SeoAppRun::find($run['runId'])->trigger);
        $this->assertSame([$site->id], array_column($run['sites'], 'id'));
        $this->assertSame([null, false], [$hello()['readyBatch'], $hello()['now']]);
        // Fix now is still Fix now
        $this->travelTo(Carbon::parse('2026-12-18 10:52', 'Asia/Manila'));
        $this->actingAs($this->admin())->postJson('/seo-app-now')->assertOk();
        $this->assertTrue($hello()['now']);
        $this->assertSame('now', SeoAppRun::find($this->api($token, 'start', ['trigger' => 'now'])->json('data.runId'))->trigger);

        // a batch switched on by hand starts it too
        SeoSetting::for($uid)->update(['readyNew' => false]);
        $b3 = PlanMaker::newBatch($uid, 'anee', 0);
        $this->thing($b3, $site, ['title' => 'Give palay a heading', 'issueIds' => [$this->issue($site)->id]]);
        $this->travelTo(Carbon::parse('2026-12-18 11:00', 'Asia/Manila'));
        $this->assertNull($hello()['readyBatch'], 'not switched on yet');
        $this->assertStringContainsString('The desktop app starts on it within about 10 minutes.',
            $this->actingAs($this->admin())->postJson('/seo-plans-batch', ['id' => $b3->id, 'act' => 'ready', 'on' => 1])->assertOk()->json('message'));
        $this->assertSame('wait', $hello()['readyBatch']);
        $this->travelTo(Carbon::parse('2026-12-18 11:06', 'Asia/Manila'));
        $this->assertTrue($hello()['now']);
        $this->assertTrue($this->actingAs($this->admin())->get('/seo-plans?business=anee')->assertOk()->viewData('app')['whenReady']);

        // switched off in Settings: it waits for its days again (and so with automatic fixing off)
        $save = fn (array $d) => $this->actingAs($this->admin())->postJson('/seo-app-save', $d + ['autoFix' => 1, 'fixDays' => [2, 5], 'fixTime' => '10:00', 'autoAnalyze' => 1, 'analyzeDays' => [1, 4], 'analyzeTime' => '06:00', 'readyNew' => 1])->assertOk();
        $save([]);
        $this->assertTrue($hello()['now'], 'left out: the switch keeps what it was');
        $this->assertFalse($save(['fixWhenReady' => 0])->json('data.fixWhenReady'));
        $f = $hello();
        $this->assertSame([false, null, false], [$f['whenReady'], $f['readyBatch'], $f['now']]);
        $save(['fixWhenReady' => 1, 'autoFix' => 0]);
        $this->assertSame([false, false], [$hello()['whenReady'], $hello()['now']]);
        $save(['fixWhenReady' => 1]);
        $this->assertTrue($hello()['now']);
    }

    /** MySQL refuses what is longer than its column (SQLite does not say so). */
    public function test_long_words_fit_their_columns(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $t = $this->thing($this->batch($site, 1, ['readyToFix' => true]), $site);
        $run = SeoAppRun::create(['usersId' => $site->usersId, 'trigger' => 'now', 'status' => SeoAppRun::RUNNING, 'machine' => str_repeat('M', 80), 'startedAt' => Carbon::now(), 'delete_status' => 'active']);
        DesktopApp::result($run, $t, 'fixed', str_repeat('ñ🌾', 1500), str_repeat('a', 40));
        $t->refresh();
        $this->assertSame([1000, 2000], [mb_strlen($t->note), mb_strlen($t->agentNote)]);

        foreach (range(1, 130) as $n) {
            $run->addLines([str_repeat('ñ', 1000) . $n]);
        }
        $this->assertLessThan(200000, strlen($run->log));
        $this->assertTrue(mb_check_encoding($run->log, 'UTF-8'), 'the start is not cut through a letter');
        $this->assertStringEndsWith('130', $run->log);

        $this->aneePage();
        $x = $this->issue($site, ['url' => self::PAGE, 'fixType' => 'auto', 'fixField' => 'title', 'fixer' => 'anee.as_site_pages', 'currentValue' => 'Palay']);
        $this->assertTrue(DesktopApp::approve($run, $x, 'Pagtatanim ng palay')['applied']);
        $this->assertSame(80, mb_strlen(DB::table('seo_fix_log')->value('appliedBy')));
    }

    public function test_a_finished_ready_batch_is_marked_done_as_soon_as_all_is_done(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $ready = ['readyToFix' => true, 'readyAt' => Carbon::now()];
        $done = ['status' => SeoPlanItem::DONE, 'doneAt' => Carbon::now()->subHours(20), 'doneBy' => DesktopApp::WHO];
        $b = $this->batch($site, 1, $ready + ['startedAt' => Carbon::now()->subHours(20)]);
        $this->thing($b, $site, $done);
        $this->thing($b, $site, ['status' => SeoPlanItem::SKIPPED]);
        $left = $this->batch($site, 2, $ready);      // a thing for a person is still to do
        $this->thing($left, $site, $done);
        $this->thing($left, $site, ['agentState' => 'person']);
        $mine = $this->batch($site, 3);               // not switched ready: archived by itself (2026-12-24, PlanResults::archiveFinished)
        $this->thing($mine, $site, $done);
        $skipped = $this->batch($site, 4, $ready);    // nothing was done in it
        $this->thing($skipped, $site, ['status' => SeoPlanItem::SKIPPED]);

        // 2026-12-29 (the user: "if a batch has all done like 10 of 10 done, then auto mark that batch as done"): at once, no day's wait
        $this->assertSame(1, DesktopApp::closeFinished(), 'all done: marked done at once');
        $this->artisan('seo:work')->assertExitCode(0);
        $this->assertSame([SeoPlanBatch::DONE, SeoPlanBatch::OPEN, SeoPlanBatch::DONE, SeoPlanBatch::OPEN], array_map(fn ($x) => $x->refresh()->status, [$b, $left, $mine, $skipped]));
        $this->assertSame([DesktopApp::WHO, PlanResults::ARCHIVER], [$b->doneBy, $mine->doneBy], 'a ready batch is the desktop app\'s to close');
        $this->assertNotNull($b->nextRecordAt, 'what changes after it is recorded');
        $this->assertNotNull($b->baseline);
        $this->assertSame(0, DesktopApp::closeFinished());

        // a fix taken back (or undone) later brings the batch back to Batches, with the thing to do again
        $fix = SeoPlanItem::active()->where('batchId', $b->id)->where('status', SeoPlanItem::DONE)->sole();
        \App\Modules\SeoManager\Services\Plans\Plans::reopen($fix);
        $this->assertSame([SeoPlanBatch::OPEN, null, SeoPlanItem::TODO], [$b->refresh()->status, $b->doneBy, $fix->refresh()->status]);
    }

    // ------------------------------------------------------------------ Settings

    public function test_settings_save_the_days_and_fix_now_needs_the_app(): void
    {
        $this->site('anee', 'https://anee.io');
        $this->actingAs($this->admin())->get('/seo-settings')->assertOk()->assertSee('Desktop app: fixes the websites by itself');
        $this->actingAs($this->admin())->postJson('/seo-app-now')->assertStatus(422);

        $save = fn (array $d) => $this->actingAs($this->admin())->postJson('/seo-app-save', $d + ['autoFix' => 1, 'fixDays' => [1, 4], 'fixTime' => '21:30', 'autoAnalyze' => 1, 'analyzeDays' => [7], 'analyzeTime' => '05:00', 'readyNew' => 1]);
        $save(['fixDays' => []])->assertStatus(422);
        $save(['analyzeTime' => 'soon'])->assertStatus(422);
        $d = $save([])->assertOk()->json('data');
        $this->assertSame(['Monday and Thursday at 21:30', 'Sunday at 05:00', true], [$d['fix']['label'], $d['analyze']['label'], $d['readyNew']]);
        $s = SeoSetting::for($this->admin()->id);
        $this->assertSame(['1,4', '21:30', '7', '05:00'], [$s->fixDays, $s->fixTime, $s->analyzeDays, $s->analyzeTime]);

        // off keeps the days it had
        $save(['autoFix' => 0, 'fixDays' => [], 'fixTime' => ''])->assertOk();
        $s->refresh();
        $this->assertSame([false, '1,4'], [$s->autoFix, $s->fixDays]);

        $token = $this->pair();
        $this->actingAs($this->admin())->postJson('/seo-app-now')->assertOk()->assertJsonPath('message', 'The desktop app starts when your computer is on and it is running. No batch is switched to "Ready to be fixed" yet, so it will find nothing to do.');
        $this->api($token, 'hello')->assertOk();
        $this->actingAs($this->admin())->postJson('/seo-app-now')->assertOk()->assertJsonPath('message', 'The desktop app starts within 5 minutes. No batch is switched to "Ready to be fixed" yet, so it will find nothing to do.');
        $st = $this->actingAs($this->admin())->getJson('/seo-app-status')->assertOk()->json('data');
        $this->assertSame([true, true], [$st['app']['paired'], $st['fix']['now']]);

        $res = $this->actingAs($this->admin())->get('/seo-app-download');
        if (SeoDesktop::available()) {
            $res->assertOk();
            $this->assertStringContainsString('DS-AXIS-Desktop-' . SeoDesktop::version() . '.exe', $res->headers->get('content-disposition'));
        } else {
            $res->assertRedirect(route('seo.settings'));
        }
    }

    // ------------------------------------------------------------------ the automatic analysis

    public function test_the_automatic_analysis_starts_at_its_time_for_each_company(): void
    {
        $this->site('anee', 'https://anee.io');
        $this->site('anee', 'https://shop.anee.io');
        $this->site('tg', 'https://touristguide.ph');
        $s = SeoSetting::for($this->admin()->id);

        $this->assertSame(0, AutoAnalyze::work());
        $this->assertSame('2026-12-18 10:00', $s->refresh()->lastAutoAnalyzeAt->timezone('Asia/Manila')->format('Y-m-d H:i'), 'the first time only starts counting');
        $this->assertSame(0, SeoPlan::count());

        $this->travelTo(Carbon::parse('2026-12-21 05:59', 'Asia/Manila'));   // Monday, before 06:00
        $this->assertSame(0, AutoAnalyze::work());
        $this->travelTo(Carbon::parse('2026-12-21 06:01', 'Asia/Manila'));
        $this->assertSame(2, AutoAnalyze::work(), 'one analysis per company');
        $this->assertEqualsCanonicalizing(['anee', 'tg'], SeoPlan::pluck('businessKey')->all());
        $this->assertSame(0, AutoAnalyze::work(), 'once');

        $s->refresh()->update(['autoAnalyze' => false]);
        $this->travelTo(Carbon::parse('2026-12-24 06:01', 'Asia/Manila'));
        $this->assertSame(0, AutoAnalyze::work());
    }

    // ------------------------------------------------------------------ the sitemap

    public function test_the_sitemap_is_sent_to_google_once_it_opens(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $site->update(['sitemapDueAt' => Carbon::now()->subMinute()]);
        $this->assertSame(0, SitemapPing::work());
        $this->assertStringContainsString('no Google key', $site->refresh()->sitemapError);
        $this->assertNull($site->sitemapDueAt);

        $this->withGoogle();
        $put = [];
        $map = 404;
        $answer = 200;
        Http::fake(function (Request $r) use (&$put, &$map, &$answer) {
            if (str_contains($r->url(), 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]);
            }
            if ($r->url() === 'https://anee.io/sitemap.xml') {
                return Http::response(self::sitemap(['https://anee.io/']), $map);
            }
            if ($r->method() === 'GET' && str_contains($r->url(), 'webmasters/v3/sites')) {
                return Http::response(['siteEntry' => [['siteUrl' => 'sc-domain:anee.io', 'permissionLevel' => 'siteFullUser']]]);
            }
            if ($r->method() === 'PUT') {
                $put[] = $r->url();

                return $answer === 200 ? Http::response('', 204) : Http::response(['error' => ['code' => 403, 'message' => 'User does not have sufficient permission for site.']], 403);
            }

            return Http::response('', 404);
        });

        // the site is still going live: tried again in 30 minutes
        $site->update(['sitemapDueAt' => Carbon::now()->subMinute(), 'sitemapError' => null]);
        $this->assertSame(0, SitemapPing::work());
        $site->refresh();
        $this->assertSame([1, '2026-12-18 10:30'], [$site->sitemapTries, $site->sitemapDueAt->timezone('Asia/Manila')->format('Y-m-d H:i')]);
        $this->assertStringContainsString('does not open yet (HTTP 404)', $site->sitemapError);
        $this->assertSame([], $put);

        $map = 200;
        $this->travel(31)->minutes();
        $this->assertSame(1, SitemapPing::work());
        $site->refresh();
        $this->assertSame(['https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Aanee.io/sitemaps/https%3A%2F%2Fanee.io%2Fsitemap.xml'], $put);
        $this->assertNull($site->sitemapDueAt);
        $this->assertNull($site->sitemapError);
        $this->assertSame('2026-12-18 10:31', $site->sitemapSentAt->timezone('Asia/Manila')->format('Y-m-d H:i'));

        // Full on Search Console and still refused: says so, with Google's words
        $answer = 403;
        $site->update(['sitemapDueAt' => Carbon::now()->subMinute()]);
        SitemapPing::work();
        $this->assertStringContainsString('though seo-reader@axis-seo-test.iam.gserviceaccount.com is Full on sc-domain:anee.io', $site->refresh()->sitemapError);
        $this->assertStringContainsString('Google said: User does not have sufficient permission for site.', $site->sitemapError);

        // given up after 4 tries
        $site->update(['sitemapTries' => SitemapPing::TRIES - 1, 'sitemapDueAt' => Carbon::now()->subMinute()]);
        SitemapPing::work();
        $this->assertNull($site->refresh()->sitemapDueAt);
    }

    /**
     * The user, 2026-12-22: "Search Console did not take the sitemap: User does not have sufficient permission for site
     * 'sc-domain:anee.io' ... Give ...-compute@developer.gserviceaccount.com Full permission ... but I already just updated
     * full access to the search console". The sitemap goes to the property the account is Full on; a refusal says what
     * Search Console shows for the account; "Send now" sends it at once.
     */
    public function test_the_sitemap_goes_where_the_account_is_full_and_a_refusal_says_what_google_shows(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $this->withGoogle();
        $entries = [];
        $put = [];
        Http::fake(function (Request $r) use (&$entries, &$put) {
            if (str_contains($r->url(), 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]);
            }
            if ($r->url() === 'https://anee.io/sitemap.xml') {
                return Http::response(self::sitemap(['https://anee.io/']), 200);
            }
            if ($r->method() === 'GET' && str_contains($r->url(), 'webmasters/v3/sites')) {
                return Http::response(['siteEntry' => $entries]);
            }
            if ($r->method() === 'PUT') {
                $put[] = urldecode(explode('/sites/', $r->url())[1]);
                $full = collect($entries)->contains(fn ($e) => str_starts_with(urldecode(explode('/sites/', $r->url())[1]), $e['siteUrl'] . '/') && in_array($e['permissionLevel'], ['siteOwner', 'siteFullUser'], true));

                return $full ? Http::response('', 204) : Http::response(['error' => ['code' => 403, 'message' => "User does not have sufficient permission for site 'x'. See also: https://support.google.com/webmasters/answer/2451999."]], 403);
            }

            return Http::response('', 404);
        });
        $send = function () use ($site) {
            $site->update(['sitemapDueAt' => Carbon::now()->subMinute(), 'sitemapTries' => 0, 'sitemapError' => null]);
            SitemapPing::work();

            return (string) $site->refresh()->sitemapError;
        };
        $who = 'seo-reader@axis-seo-test.iam.gserviceaccount.com';

        // not on any property of the site
        $entries = [['siteUrl' => 'sc-domain:other.ph', 'permissionLevel' => 'siteOwner']];
        $this->assertSame('Not sent: Search Console does not show ' . $who . ' on any property of anee.io. Add exactly this email in Search Console > Settings > Users and permissions > Add user, with Full permission, then press Send now.', $send());
        $this->assertSame([], $put);
        $this->assertNull($site->sitemapDueAt);

        // Restricted on the domain property only: Google is asked, says no, and DS AXIS says what to change
        $entries = [['siteUrl' => 'sc-domain:anee.io', 'permissionLevel' => 'siteRestrictedUser']];
        $this->assertSame('Search Console said no: ' . $who . ' is Restricted on sc-domain:anee.io. Make it Full in Search Console > Settings > Users and permissions (⋮ beside it > Change permission), then press Send now.', $send());
        $this->assertSame(['sc-domain:anee.io/sitemaps/https://anee.io/sitemap.xml'], $put);
        $this->assertNotNull($site->sitemapDueAt);   // tried again in 30 minutes

        // Restricted on the domain, Full on the URL-prefix property (the permission was given there): that one is used
        $put = [];
        $entries = [['siteUrl' => 'sc-domain:anee.io', 'permissionLevel' => 'siteRestrictedUser'], ['siteUrl' => 'https://anee.io/', 'permissionLevel' => 'siteFullUser'], ['siteUrl' => 'https://shop.anee.io/', 'permissionLevel' => 'siteOwner']];
        $this->assertSame('', $send());
        $this->assertSame(['https://anee.io//sitemaps/https://anee.io/sitemap.xml'], $put);
        $this->assertNotNull($site->sitemapSentAt);

        // the domain property wins when both are Full
        $put = [];
        $entries = [['siteUrl' => 'https://anee.io/', 'permissionLevel' => 'siteFullUser'], ['siteUrl' => 'sc-domain:anee.io', 'permissionLevel' => 'siteOwner']];
        $this->assertSame('', $send());
        $this->assertSame(['sc-domain:anee.io/sitemaps/https://anee.io/sitemap.xml'], $put);

        // a property typed in for the site that the account is not on: said so
        $put = [];
        $site->update(['gscProperty' => 'https://www.anee.io/']);
        $entries = [['siteUrl' => 'sc-domain:other.ph', 'permissionLevel' => 'siteOwner']];
        $this->assertSame('Search Console said no: ' . $who . ' is not a user of https://www.anee.io/. Add exactly this email in Search Console > Settings > Users and permissions > Add user, with Full permission, then press Send now.', $send());
        $site->update(['gscProperty' => null]);

        // "Send now" in Settings: at once, the result and the card's state back; another admin's site is not known
        $put = [];
        $entries = [['siteUrl' => 'sc-domain:anee.io', 'permissionLevel' => 'siteRestrictedUser']];
        $site->update(['sitemapTries' => SitemapPing::TRIES, 'sitemapDueAt' => null]);
        $res = $this->actingAs($this->admin())->postJson('/seo-app-sitemap', ['id' => $site->id])->assertStatus(422);
        $this->assertStringContainsString('is Restricted on sc-domain:anee.io', $res->json('message'));
        $this->assertStringContainsString('is Restricted on sc-domain:anee.io', $res->json('data.sites.0.sitemap.error'));
        $this->assertSame(1, $site->refresh()->sitemapTries);   // counted from 0 again: 3 more tries by themselves
        $this->assertNotNull($site->sitemapDueAt);
        $entries = [['siteUrl' => 'sc-domain:anee.io', 'permissionLevel' => 'siteFullUser']];   // the admin changed it to Full
        $res = $this->actingAs($this->admin())->postJson('/seo-app-sitemap', ['id' => $site->id])->assertOk();
        $this->assertSame('Sent: Search Console has the sitemap of anee.io again. Google reads it soon.', $res->json('message'));
        $this->assertSame(['2026-12-18 10:00', null, null], [$res->json('data.sites.0.sitemap.sentAt'), $res->json('data.sites.0.sitemap.error'), $res->json('data.sites.0.sitemap.dueAt')]);
        $this->assertCount(2, $put);
        $this->actingAs($this->admin('other@example.test'))->postJson('/seo-app-sitemap', ['id' => $site->id])->assertStatus(404);
        $this->actingAs($this->admin())->get('/seo-settings')->assertOk()->assertSee('seo-app-sitemap', false);
    }

    // ------------------------------------------------------------------ before the migration

    public function test_without_its_tables_everything_else_still_works(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $this->thing($this->batch($site), $site);
        $token = $this->pair();
        $migration = require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_21_700000_seo_manager_desktop_app.php');
        $migration->up();   // twice: nothing happens
        $migration->down();
        DesktopApp::forget();

        $this->assertFalse(DesktopApp::ready());
        $this->api($token, 'hello')->assertStatus(503);
        $this->actingAs($this->admin())->getJson('/seo-app-status')->assertStatus(503);
        $this->actingAs($this->admin())->get('/seo-settings')->assertOk()->assertDontSee('Desktop app: fixes the websites by itself');
        $this->assertNull($this->actingAs($this->admin())->get('/seo-plans?business=anee')->assertOk()->viewData('app'));
        $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->assertOk();
        $this->assertSame(1, PlanMaker::newBatch($this->admin()->id, 'anee', 0)->number - 1);
        $this->assertSame(0, AutoAnalyze::work());
        $this->assertSame(0, SitemapPing::work());
        $this->artisan('seo:work')->assertSuccessful();

        $migration->up();
        DesktopApp::forget();
        $this->assertTrue(DesktopApp::ready());
    }
}
