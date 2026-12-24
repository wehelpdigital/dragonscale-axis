<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoAccountChange;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoResearch;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Accounts\AccountWork;
use App\Modules\SeoManager\Services\Accounts\LeaveOut;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Things to do that are settings in the admin's accounts, done by DS AXIS itself: Google Analytics
 * through its Admin API (a stand-in that answers as Google documents it), the tracked keywords in
 * DS AXIS and in Ubersuggest (its official connection, faked), Claude choosing from the fixed list.
 */
class AccountWorkTest extends SeoTestCase
{
    use FakesUbersuggest;

    const PID = '562477964';
    const STREAM = 'properties/562477964/dataStreams/77';

    private SeoSite $site;
    private SeoPlanBatch $b;
    /** fn (array $input): array, Claude's answer. */
    private $claude;
    private array $asked = [];
    /** editor | viewer | off (the Admin API not turned on) */
    private string $gaRole = 'editor';
    /** [method, path?query, body, token] */
    private array $gaCalls = [];
    private array $gaKeyEvents = [];
    private string $gaRetention = 'TWO_MONTHS';
    private array $gaEnhanced = [];
    private array $gaRules = [];
    private array $gaDims = [];
    private int $gaNext = 10;
    /** The Ubersuggest project's keywords: phrase => [{lang, loc_id}], and how it writes them. */
    private array $ubMap = [];
    private int $ubLimit = 150;
    private string $ubWrites = 'replace';   // replace | merge (it does not take phrases out) | drops (it loses one by itself)
    /** The Data API reports asked for (other than the top events), and their rows by dimensions ("country,deviceCategory"). */
    private array $gaReports = [];
    private array $lookRows = [];
    /** The website's pages (url => html), and every address opened. */
    private array $pages = [];
    private array $opened = [];

    protected function setUp(): void
    {
        parent::setUp();
        AccountWork::forget();
        DesktopApp::forget();
        $this->gaKeyEvents = [['name' => 'properties/' . self::PID . '/keyEvents/1', 'eventName' => 'purchase', 'countingMethod' => 'ONCE_PER_EVENT']];
        $this->gaEnhanced = ['name' => self::STREAM . '/enhancedMeasurementSettings', 'streamEnabled' => true, 'scrollsEnabled' => true, 'outboundClicksEnabled' => true, 'siteSearchEnabled' => true,
            'videoEngagementEnabled' => false, 'fileDownloadsEnabled' => true, 'pageChangesEnabled' => true, 'formInteractionsEnabled' => false, 'searchQueryParameter' => 'q,s'];
        $this->claude = fn () => ['handles' => 'none', 'ops' => [], 'forYou' => [], 'summary' => '', 'why' => 'Work on the website.'];
        Http::fake(function (Request $r) {
            $url = $r->url();
            if (str_contains($url, 'ubersuggest-mcp')) {
                return null;   // its own stand-in answers (Laravel asks every fake; the first answer counts)
            }
            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                $claims = json_decode(base64_decode(strtr(explode('.', $r['assertion'])[1], '-_', '+/')), true);

                return Http::response(['access_token' => str_contains($claims['scope'], 'analytics.edit') ? 'ya29.edit' : 'ya29.read', 'expires_in' => 3600]);
            }
            if (str_contains($url, 'analyticsadmin.googleapis.com')) {
                return $this->ga($r);
            }
            if (str_contains($url, 'analyticsdata.googleapis.com') && array_column($r->data()['dimensions'] ?? [], 'name') !== ['eventName']) {
                $body = $r->data();
                $this->gaReports[] = $body;
                $dims = array_column($body['dimensions'] ?? [], 'name');
                $mets = array_column($body['metrics'] ?? [], 'name');

                return Http::response(['dimensionHeaders' => array_map(fn ($d) => ['name' => $d], $dims), 'metricHeaders' => array_map(fn ($m) => ['name' => $m, 'type' => 'TYPE_FLOAT'], $mets),
                    'rows' => array_map(fn ($row) => ['dimensionValues' => array_map(fn ($v) => ['value' => (string) $v], array_slice($row, 0, count($dims))),
                        'metricValues' => array_map(fn ($v) => ['value' => (string) $v], array_slice($row, count($dims)))], $this->lookRows[implode(',', $dims)] ?? [])]);
            }
            if (str_contains($url, 'analyticsdata.googleapis.com')) {
                $rows = ['page_view' => 9000, 'session_start' => 3100, 'form_start' => 120, 'form_submit' => 40, 'sign_up' => 3];

                return Http::response(['dimensionHeaders' => [['name' => 'eventName']], 'metricHeaders' => [['name' => 'eventCount', 'type' => 'TYPE_INTEGER']],
                    'rows' => array_map(fn ($k, $v) => ['dimensionValues' => [['value' => $k]], 'metricValues' => [['value' => (string) $v]]], array_keys($rows), $rows)]);
            }
            if (str_contains($url, 'api.anthropic.com')) {
                $in = json_decode($r['messages'][0]['content'], true);
                $this->asked[] = [$r['system'], $in, $r['output_config']['format']['schema'] ?? null];

                return Http::response(self::claudeAnswer(($this->claude)($in)));
            }

            $this->opened[] = $url;
            if (isset($this->pages[$url])) {
                return Http::response($this->pages[$url], 200, ['Content-Type' => 'text/html']);
            }

            return Http::response('Not found', 404);
        });
        $this->withGoogle();
        $this->withClaude();
        $this->site = $this->site('anee', 'https://anee.io', ['ga4PropertyId' => self::PID]);
        $this->b = SeoPlanBatch::create(['usersId' => $this->site->usersId, 'businessKey' => 'anee', 'planId' => 1, 'number' => 1, 'status' => SeoPlanBatch::OPEN, 'readyToFix' => true, 'delete_status' => 'active']);
    }

    // ------------------------------------------------------------------ helpers

    private function thing(array $over = []): SeoPlanItem
    {
        return SeoPlanItem::create($over + ['usersId' => $this->site->usersId, 'planId' => 1, 'batchId' => $this->b->id, 'siteId' => $this->site->id, 'itemOrder' => SeoPlanItem::count() + 1,
            'title' => 'Do a thing', 'area' => 'goals', 'what' => 'Change it.', 'issueIds' => [], 'checkRule' => ['type' => 'none', 'value' => null], 'taskGroup' => 'goals', 'impact' => 'medium',
            'effort' => 'small', 'writtenBy' => 'ai', 'status' => SeoPlanItem::TODO, 'delete_status' => 'active']);
    }

    private static function op(string $op, array $over = []): array
    {
        return $over + ['op' => $op, 'event' => '', 'counting' => 'once_per_event', 'features' => [], 'conditions' => [], 'param' => '', 'name' => '', 'scope' => 'event', 'keywords' => [],
            'label' => '', 'dimensions' => [], 'metrics' => [], 'filter' => ['field' => '', 'match' => 'equals', 'value' => ''], 'days' => '28', 'urls' => []];
    }

    private function answer(array $ops, array $forYou = [], string $handles = 'all'): void
    {
        $this->claude = fn () => ['handles' => $handles, 'ops' => $ops, 'forYou' => $forYou, 'summary' => 'DS AXIS changes it.', 'why' => ''];
    }

    private function appItems(): array
    {
        return collect(DesktopApp::work($this->site->usersId))->flatMap(fn ($s) => array_merge($s['texts'], $s['content'], $s['code']))->pluck('itemId')->all();
    }

    private function data(): array
    {
        return collect($this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee&batchId=' . $this->b->id)->assertOk()->json('data.items'))->keyBy('id')->all();
    }

    private function writes(): array
    {
        return array_values(array_filter($this->gaCalls, fn ($c) => $c[0] !== 'GET'));
    }

    /** Google Analytics' Admin API, as its reference describes it (v1beta / v1alpha). */
    private function ga(Request $r)
    {
        $path = ltrim((string) parse_url($r->url(), PHP_URL_PATH), '/');
        $q = [];
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $m = $r->method();
        $token = substr((string) ($r->header('Authorization')[0] ?? ''), 7);
        $this->gaCalls[] = [$m, $path . ($q ? '?' . http_build_query($q) : ''), $r->data(), $token];
        $err = fn (int $code, string $msg, string $status, array $details = []) => Http::response(['error' => ['code' => $code, 'message' => $msg, 'status' => $status] + ($details ? ['details' => $details] : [])], $code);
        if ($this->gaRole === 'off') {
            return $err(403, 'Google Analytics Admin API has not been used in project 1234567890 before or it is disabled. Enable it by visiting https://console.developers.google.com/apis/api/analyticsadmin.googleapis.com/overview?project=1234567890 then retry.',
                'PERMISSION_DENIED', [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'SERVICE_DISABLED']]);
        }
        if ($m !== 'GET') {
            $this->assertSame('ya29.edit', $token, 'a change asks for the analytics.edit scope');
            if ($this->gaRole === 'viewer') {
                return $err(403, 'User does not have sufficient permissions for this property.', 'PERMISSION_DENIED');
            }
        } else {
            $this->assertSame('ya29.read', $token, 'reading needs only the read-only scope');
        }
        $p = 'properties/' . self::PID;
        $body = $r->data();
        switch (true) {
            case $m === 'GET' && $path === 'v1beta/' . $p:
                return Http::response(['name' => $p, 'parent' => 'accounts/1234', 'displayName' => 'anee.io', 'timeZone' => 'Asia/Manila']);
            case $m === 'GET' && $path === 'v1beta/' . $p . '/dataStreams':
                return Http::response(['dataStreams' => [
                    ['name' => $p . '/dataStreams/5', 'type' => 'ANDROID_APP_DATA_STREAM', 'displayName' => 'App'],
                    ['name' => self::STREAM, 'type' => 'WEB_DATA_STREAM', 'displayName' => 'anee.io', 'webStreamData' => ['measurementId' => 'G-TEST123', 'defaultUri' => 'https://anee.io']],
                ]]);
            case $m === 'GET' && $path === 'v1beta/' . $p . '/keyEvents':
                return Http::response(['keyEvents' => $this->gaKeyEvents]);
            case $m === 'POST' && $path === 'v1beta/' . $p . '/keyEvents':
                $k = ['name' => $p . '/keyEvents/' . ++$this->gaNext, 'eventName' => $body['eventName'], 'countingMethod' => $body['countingMethod'] ?? 'ONCE_PER_EVENT', 'custom' => true, 'deletable' => true];
                $this->gaKeyEvents[] = $k;

                return Http::response($k);
            case $m === 'DELETE' && str_starts_with($path, 'v1beta/' . $p . '/keyEvents/'):
                $before = count($this->gaKeyEvents);
                $this->gaKeyEvents = array_values(array_filter($this->gaKeyEvents, fn ($k) => $k['name'] !== substr($path, 7)));

                return $before === count($this->gaKeyEvents) ? $err(404, 'Requested entity was not found.', 'NOT_FOUND') : Http::response([]);
            case $path === 'v1beta/' . $p . '/dataRetentionSettings':
                if ($m === 'PATCH') {
                    $this->assertSame('eventDataRetention', $q['updateMask'] ?? null);
                    $this->gaRetention = $body['eventDataRetention'];
                }

                return Http::response(['name' => $p . '/dataRetentionSettings', 'eventDataRetention' => $this->gaRetention, 'resetUserDataOnNewActivity' => true]);
            case $path === 'v1alpha/' . self::STREAM . '/enhancedMeasurementSettings':
                if ($m === 'PATCH') {
                    foreach (explode(',', $q['updateMask'] ?? '') as $f) {
                        $this->gaEnhanced[$f] = $body[$f];
                    }
                }

                return Http::response($this->gaEnhanced);
            case $path === 'v1alpha/' . self::STREAM . '/eventCreateRules':
                if ($m === 'POST') {
                    $rule = ['name' => self::STREAM . '/eventCreateRules/' . ++$this->gaNext] + $body;
                    $this->gaRules[] = $rule;

                    return Http::response($rule);
                }

                return Http::response(['eventCreateRules' => $this->gaRules]);
            case $m === 'DELETE' && str_starts_with($path, 'v1alpha/' . self::STREAM . '/eventCreateRules/'):
                $this->gaRules = array_values(array_filter($this->gaRules, fn ($x) => $x['name'] !== substr($path, 8)));

                return Http::response([]);
            case $path === 'v1beta/' . $p . '/customDimensions':
                if ($m === 'POST') {
                    $d = ['name' => $p . '/customDimensions/' . ++$this->gaNext] + $body;
                    $this->gaDims[] = $d;

                    return Http::response($d);
                }

                return Http::response(['customDimensions' => $this->gaDims]);
            case $m === 'POST' && str_ends_with($path, ':archive'):
                $this->gaDims = array_values(array_filter($this->gaDims, fn ($d) => 'v1beta/' . $d['name'] . ':archive' !== $path));

                return Http::response([]);
        }

        return $err(404, 'Not found: ' . $m . ' ' . $path, 'NOT_FOUND');
    }

    /** Ubersuggest's project for anee.io: the tools DS AXIS uses, writing as $ubWrites says. */
    private function ubProjectFake(array $map): void
    {
        $this->ubMap = $map;
        $this->ubAnswers = [
            'user_limits' => fn () => ['usage' => ['projects' => [
                ['id' => 'p-vet', 'domain' => 'veterinarydentistry.net', 'keywords' => ['used' => 16, 'limit' => 150]],
                ['id' => 'p-anee', 'domain' => 'anee.io', 'keywords' => ['used' => array_sum(array_map('count', $this->ubMap)), 'limit' => $this->ubLimit]],
            ]]],
            'get_project' => fn ($a) => ['project' => ['id' => $a['project_id'], 'domain' => 'anee.io', 'locations' => [['lang' => 'en', 'loc_id' => 2608]], 'keywords' => $this->ubMap ?: new \stdClass(),
                'limits' => ['keywords' => ['limit' => $this->ubLimit, 'used' => array_sum(array_map('count', $this->ubMap))]]]],
            'add_project_keywords' => function ($a) {
                $this->assertSame('p-anee', $a['project_id']);
                $new = (array) $a['keywords'];
                $next = $this->ubWrites === 'merge' ? $this->ubMap + $new : $new;
                if (array_sum(array_map('count', $next)) > $this->ubLimit) {
                    return 'Error: Invalid project parameter: keywords';
                }
                if ($this->ubWrites === 'drops' && count($next) > 2) {
                    array_shift($next);
                    $this->ubWrites = 'replace';
                }
                $this->ubMap = $next;

                return ['success' => true];
            },
        ];
        $this->connectUbersuggest();   // its stand-in, once
    }

    private static function ubMapOf(array $words): array
    {
        return array_fill_keys($words, [['lang' => 'en', 'loc_id' => 2608]]);
    }

    // ------------------------------------------------------------------ tests

    public function test_a_google_analytics_thing_is_done_by_ds_axis_and_can_be_undone(): void
    {
        $t = $this->thing(['title' => "Count 'form_submit' as a goal in Google Analytics", 'what' => 'Mark form_submit as a key event so sign-up forms count.',
            'agentState' => 'not_possible', 'agentNote' => 'This is a setting in Google Analytics, not in the website\'s code.']);
        $other = $this->thing(['title' => 'Shorten the palay page title', 'what' => 'Cut it to 60 characters.', 'area' => 'content', 'taskGroup' => 'titles']);
        $this->assertSame(['ga'], AccountWork::about($t));
        $this->assertSame([], AccountWork::about($other));
        $this->assertNotContains($t->id, $this->appItems(), 'the desktop app leaves it to DS AXIS');
        $this->assertContains($other->id, $this->appItems());

        $this->answer([self::op('ga_key_event_add', ['event' => 'form_submit'])]);
        $this->assertSame(1, AccountWork::work());
        $this->assertCount(1, $this->asked, 'one question to Claude, only for the Google Analytics thing');
        [$system, $in, $schema] = $this->asked[0];
        $this->assertStringContainsString('ga_key_event_add', $system);
        $this->assertSame("Count 'form_submit' as a goal in Google Analytics", $in['thing']['title']);
        $this->assertStringContainsString('not in the website', $in['desktopAppSaid']);
        $this->assertSame(40, $in['accounts']['ga']['topEventsLast28Days']['form_submit']);
        $this->assertSame('purchase', $in['accounts']['ga']['keyEvents'][0]['eventName']);
        $this->assertSame(self::STREAM, $in['accounts']['ga']['stream'], 'the web stream of the site, not the app');
        $this->assertArrayNotHasKey('_ga', $in['accounts']['ga']);
        $this->assertSame(AccountWork::OPS, $schema['properties']['ops']['items']['properties']['op']['enum']);

        $w = $this->writes();
        $this->assertCount(1, $w);
        $this->assertSame(['POST', 'v1beta/properties/' . self::PID . '/keyEvents', ['eventName' => 'form_submit', 'countingMethod' => 'ONCE_PER_EVENT'], 'ya29.edit'], $w[0]);
        $t->refresh();
        $this->assertSame(SeoPlanItem::DONE, $t->status);
        $this->assertSame('DS AXIS', $t->doneBy);
        $this->assertSame('done', $t->acctState);
        $this->assertStringContainsString('counts "form_submit" as a key event', $t->note);
        $c = SeoAccountChange::sole();
        $this->assertSame(['ga', 'ga_key_event_add', $t->id], [$c->service, $c->op, (int) $c->itemId]);
        $this->assertNotNull(SeoPlanBatch::find($this->b->id)->startedAt, 'an analysis does not replace the batch now');

        $d = $this->data()[$t->id];
        $this->assertSame('done', $d['acct']['state']);
        $this->assertSame('Google Analytics counts "form_submit" as a key event now', $d['acctChanges'][0]['label']);
        $this->assertSame([], $d['acctAbout'], 'nothing to offer on a done thing');
        $this->assertSame(0, AccountWork::work(), 'done once');

        // Undo: Google forgets the key event, the thing is to do again and stays so
        $this->actingAs($this->admin())->postJson('/seo-plans-account', ['id' => $c->id])->assertOk()->assertJsonPath('message', 'Undone: ' . $c->label . '.');
        $this->assertSame(['DELETE', 'v1beta/' . $c->after['name']], array_slice(last($this->writes()), 0, 2));
        $this->assertNotContains('form_submit', array_column($this->gaKeyEvents, 'eventName'));
        $t->refresh();
        $this->assertSame([SeoPlanItem::TODO, 'undone'], [$t->status, $t->acctState]);
        $this->assertSame(0, AccountWork::work(), 'not done again by itself');
        $this->assertNotContains($t->id, $this->appItems());
        $this->actingAs($this->admin())->postJson('/seo-plans-account', ['id' => $c->id])->assertStatus(422);

        // "Do it again"
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $t->id, 'act' => 'acct-do'])->assertOk()->assertJsonPath('data.item.acct.state', 'asked');
        $this->assertSame(1, AccountWork::work());
        $this->assertSame([SeoPlanItem::DONE, 'done'], [$t->fresh()->status, $t->fresh()->acctState]);
        $this->assertContains('form_submit', array_column($this->gaKeyEvents, 'eventName'));
    }

    public function test_what_google_keeps_to_its_own_screens_becomes_steps_and_the_rest_is_done(): void
    {
        $t = $this->thing(['title' => 'Find and remove robot or broken visits from Google Analytics', 'what' => 'Keep 14 months of data, measure forms and filter out the office.']);
        $this->answer([
            self::op('ga_retention_14_months'),
            self::op('ga_enhanced_on', ['features' => ['form_interactions', 'scrolls']]),
            self::op('ga_event_rule_add', ['event' => 'sign_up', 'conditions' => [['field' => 'event_name', 'match' => 'equals', 'value' => 'page_view'], ['field' => 'page_location', 'match' => 'contains', 'value' => '/thank-you']]]),
            self::op('ga_custom_dimension_add', ['param' => 'crop', 'name' => 'Crop', 'scope' => 'event']),
        ], ['Admin > Data streams > anee.io > Configure tag settings > Show more > Define internal traffic: add your office address.', 'Admin > Data filters: set "Internal Traffic" to Active.'], 'part');
        AccountWork::work();

        $t->refresh();
        $this->assertSame(SeoPlanItem::TODO, $t->status, 'the rest is the admin\'s');
        $this->assertSame('person', $t->acctState);
        $this->assertCount(2, $t->acctSteps['steps']);
        $this->assertSame([['label' => 'Open Google Analytics', 'url' => 'https://analytics.google.com/analytics/web/#/a1234p' . self::PID . '/admin']], $t->acctSteps['open']);
        $this->assertSame('FOURTEEN_MONTHS', $this->gaRetention);
        $this->assertTrue($this->gaEnhanced['formInteractionsEnabled']);
        $this->assertSame(['PATCH', 'v1alpha/' . self::STREAM . '/enhancedMeasurementSettings?updateMask=formInteractionsEnabled'], array_slice($this->writes()[1], 0, 2), 'only what was off');
        $this->assertSame('sign_up', $this->gaRules[0]['destinationEvent']);
        $this->assertSame([['field' => 'event_name', 'comparisonType' => 'EQUALS', 'value' => 'page_view'], ['field' => 'page_location', 'comparisonType' => 'CONTAINS', 'value' => '/thank-you']], $this->gaRules[0]['eventConditions']);
        $this->assertSame('crop', $this->gaDims[0]['parameterName']);
        $labels = SeoAccountChange::orderBy('id')->pluck('label')->all();
        $this->assertSame([
            'Google Analytics keeps its data 14 months now (it was 2)',
            'Google Analytics measures form interactions now (enhanced measurement)',
            'Google Analytics makes a "sign_up" event when event_name equals "page_view" and page_location contains "/thank-you"',
            'Google Analytics reports "crop" as the custom dimension "Crop" now',
        ], $labels);
        $d = $this->data()[$t->id];
        $this->assertSame('person', $d['acct']['state']);
        $this->assertCount(4, $d['acctChanges']);

        // each one can be undone on its own
        $ids = SeoAccountChange::orderBy('id')->pluck('id')->all();
        foreach ($ids as $id) {
            $this->actingAs($this->admin())->postJson('/seo-plans-account', ['id' => $id])->assertOk();
        }
        $this->assertSame('TWO_MONTHS', $this->gaRetention);
        $this->assertFalse($this->gaEnhanced['formInteractionsEnabled']);
        $this->assertTrue($this->gaEnhanced['scrollsEnabled'], 'what was on before stays on');
        $this->assertSame([], $this->gaRules);
        $this->assertSame([], $this->gaDims);

        // nothing to change: said so, and nothing is sent
        $this->gaRetention = 'FOURTEEN_MONTHS';
        $t2 = $this->thing(['title' => 'Keep Google Analytics data for 14 months']);
        $this->answer([self::op('ga_retention_14_months')]);
        $n = count($this->writes());
        AccountWork::work();
        $this->assertSame($n, count($this->writes()));
        $this->assertSame('done', $t2->fresh()->acctState);
        $this->assertStringContainsString('Already so: Google Analytics keeps its data 14 months already', $t2->fresh()->acctNote);
    }

    public function test_without_the_editor_role_or_the_api_it_says_what_to_do_and_tries_again_later(): void
    {
        $t = $this->thing(['title' => 'Mark sign_up as a key event in Google Analytics']);
        $this->answer([self::op('ga_key_event_add', ['event' => 'sign_up']), self::op('ga_retention_14_months')]);
        $this->gaRole = 'viewer';
        AccountWork::work();
        $t->refresh();
        $this->assertSame(['failed', 1, SeoPlanItem::TODO], [$t->acctState, $t->acctTries, $t->status]);
        $this->assertStringContainsString('Give seo-reader@axis-seo-test.iam.gserviceaccount.com the Editor role on this property', $t->acctNote);
        $this->assertStringContainsString('Google said: "User does not have sufficient permissions', $t->acctNote);
        $this->assertCount(1, $this->writes(), 'the next change would be refused the same way: not tried');
        $this->assertSame(0, SeoAccountChange::count());
        $this->assertNotContains($t->id, $this->appItems());

        $this->assertSame(0, AccountWork::work(), 'not again at once');
        $this->travel(31)->minutes();
        $this->gaRole = 'editor';
        $this->assertSame(1, AccountWork::work(), 'again after half an hour');
        $this->assertSame('done', $t->fresh()->acctState);

        // the Admin API is not turned on in the key's Google Cloud project
        $t2 = $this->thing(['title' => 'Count generate_lead as a key event in Google Analytics']);
        $this->answer([self::op('ga_key_event_add', ['event' => 'generate_lead'])]);
        $this->gaRole = 'off';
        AccountWork::work();
        $this->assertSame('failed', $t2->fresh()->acctState);
        $this->assertStringContainsString('The Google Analytics Admin API is not turned on for the DS AXIS key', $t2->fresh()->acctNote);
        $this->assertSame(['label' => 'Open Google Analytics', 'url' => 'https://analytics.google.com/analytics/web/#/p' . self::PID . '/admin'], $t2->fresh()->acctSteps['open'][0] ?? null);
        $this->assertStringContainsString('not turned on', $this->asked[array_key_last($this->asked)][1]['accounts']['ga']['why'], 'Claude is told too');

        // three times, then it waits for Try again
        foreach ([1, 2] as $k) {
            $this->travel(31)->minutes();
            AccountWork::work();
        }
        $this->assertSame(3, $t2->fresh()->acctTries);
        $this->travel(31)->minutes();
        $this->assertSame(0, AccountWork::work());
        $this->gaRole = 'editor';
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $t2->id, 'act' => 'acct-do'])->assertOk();
        $this->assertSame(1, AccountWork::work());
        $this->assertSame('done', $t2->fresh()->acctState);
    }

    public function test_the_tracked_keywords_change_in_ds_axis_and_in_ubersuggest(): void
    {
        // as seen on 2026-12-22: 80 tracked in DS AXIS, the Ubersuggest project full (150 of 150)
        $tracked = array_merge(['corn flakes', 'palaya natural farm', 'palayan drawing'], array_map(fn ($n) => 'palay keyword ' . $n, range(1, 77)));
        foreach ($tracked as $k) {
            SeoKeyword::create(['usersId' => $this->site->usersId, 'siteId' => $this->site->id, 'keyword' => $k, 'source' => 'ubersuggest', 'delete_status' => 'active']);
        }
        $this->ubProjectFake(self::ubMapOf(array_merge(['corn flakes', 'palaya natural farm'], array_map(fn ($n) => 'farm keyword ' . $n, range(1, 148)))));
        $t = $this->thing(['title' => 'Remove off-topic keywords from tracking and add the near-wins', 'area' => 'keywords', 'taskGroup' => 'keywords',
            'what' => "Remove 'corn flakes', 'palaya natural farm' and 'palayan drawing'. Add 'atangya', 'satellite for weather', 'palay english', 'black bug', 'stem borer in rice', 'organic fertilizer' and '534 rice variety'.",
            'why' => 'Of the 80 tracked keywords only 12 show on Google.', 'agentState' => 'not_possible', 'agentNote' => 'The list of tracked keywords is in your Ubersuggest account.']);
        $this->assertSame(['keywords'], AccountWork::about($t));
        $add = ['atangya', 'satellite for weather', 'palay english', 'black bug', 'stem borer in rice', 'organic fertilizer', '534 rice variety'];
        $this->answer([self::op('kw_track_remove', ['keywords' => ['corn flakes', 'Palaya Natural Farm', 'palayan drawing']]), self::op('kw_track_add', ['keywords' => $add])]);
        AccountWork::work();

        $in = $this->asked[0][1];
        $this->assertSame(80, $in['accounts']['keywords']['dsAxis']['count']);
        $this->assertSame([150, 150], [$in['accounts']['keywords']['ubersuggest']['used'], $in['accounts']['keywords']['ubersuggest']['limit']]);
        $this->assertArrayNotHasKey('_ub', $in['accounts']['keywords']['ubersuggest']);
        // DS AXIS's list: all of it
        $active = SeoKeyword::active()->where('siteId', $this->site->id)->pluck('keyword')->all();
        $this->assertCount(84, $active);
        $this->assertEmpty(array_intersect(['corn flakes', 'palaya natural farm', 'palayan drawing'], $active));
        $this->assertEmpty(array_diff($add, $active));
        $this->assertSame('plan', SeoKeyword::where('keyword', 'atangya')->value('source'));
        // Ubersuggest: one write, the two it had are out, only two new ones fit
        $this->assertCount(1, $this->asked('add_project_keywords'));
        $this->assertSame(150, count($this->ubMap));
        $this->assertArrayNotHasKey('corn flakes', $this->ubMap);
        $this->assertArrayHasKey('atangya', $this->ubMap);
        $this->assertArrayHasKey('satellite for weather', $this->ubMap);
        $this->assertArrayNotHasKey('palay english', $this->ubMap);
        $this->assertSame([['lang' => 'en', 'loc_id' => 2608]], $this->ubMap['atangya'], 'in the project\'s own location');

        $t->refresh();
        $this->assertSame('person', $t->acctState, 'five did not fit in Ubersuggest');
        $this->assertStringContainsString('has room for 150 tracked keywords in the anee.io project and it is full, so "palay english", "black bug", "stem borer in rice", "organic fertilizer", "534 rice variety" did not fit', $t->acctSteps['steps'][0]);
        $this->assertSame('Open Ubersuggest', $t->acctSteps['open'][0]['label']);
        $this->assertSame(['axis', 'axis', 'ubersuggest'], SeoAccountChange::orderBy('id')->pluck('service')->all());
        $this->assertSame('Ubersuggest stopped tracking "corn flakes", "palaya natural farm". Ubersuggest tracks "atangya", "satellite for weather" now.', SeoAccountChange::where('service', 'ubersuggest')->value('label'));
        $this->assertStringContainsString('Ubersuggest was not tracking "palayan drawing"', $t->acctNote);

        // Undo puts each back
        foreach (SeoAccountChange::orderByDesc('id')->pluck('id') as $id) {
            $this->actingAs($this->admin())->postJson('/seo-plans-account', ['id' => $id])->assertOk();
        }
        $this->assertArrayHasKey('corn flakes', $this->ubMap);
        $this->assertArrayNotHasKey('atangya', $this->ubMap);
        $this->assertSame(150, count($this->ubMap));
        $this->assertSame(80, SeoKeyword::active()->where('siteId', $this->site->id)->count());
        $this->assertContains('corn flakes', SeoKeyword::active()->pluck('keyword')->all());
        $this->assertNotContains('atangya', SeoKeyword::active()->pluck('keyword')->all());
    }

    public function test_what_ubersuggest_does_not_take_out_or_drops_by_itself_is_said(): void
    {
        $this->ubProjectFake(self::ubMapOf(['corn flakes', 'palay price', 'urea fertilizer']));
        $this->ubWrites = 'merge';
        $t = $this->thing(['title' => 'Stop tracking corn flakes', 'what' => 'Remove it from tracking.', 'area' => 'keywords']);
        $this->answer([self::op('kw_track_remove', ['keywords' => ['corn flakes']])]);
        AccountWork::work();
        $t->refresh();
        $this->assertSame('person', $t->acctState);
        $this->assertStringContainsString('Ubersuggest kept "corn flakes" in its rank tracking', $t->acctSteps['steps'][0]);
        $this->assertSame(0, SeoAccountChange::where('service', 'ubersuggest')->count(), 'nothing changed there');

        $this->ubWrites = 'drops';
        $t2 = $this->thing(['title' => 'Track atangya', 'what' => 'Add it to tracking.', 'area' => 'keywords']);
        $this->answer([self::op('kw_track_add', ['keywords' => ['atangya']])]);
        AccountWork::work();
        $t2->refresh();
        $this->assertSame('failed', $t2->acctState);
        $this->assertStringContainsString('Ubersuggest dropped 1 tracked keyword(s) by itself (corn flakes); DS AXIS put them back', $t2->acctNote);
        $this->assertArrayHasKey('corn flakes', $this->ubMap, 'put back');
        $this->assertArrayHasKey('atangya', $this->ubMap);
        $this->assertSame('Ubersuggest tracks "atangya" now.', SeoAccountChange::where('service', 'ubersuggest')->value('label'), 'what it did change can be undone');
    }

    /**
     * The user, 2026-12-22, about "Find and remove robot or broken visits from Google Analytics" (steps: look at the landing
     * pages, check the tag loads, define internal traffic, look at Direct by country and device): "can't my ai setup do
     * this". DS AXIS does the looking itself (reports, the tag on the pages), Claude writes up what it shows, and only
     * what Google keeps to its own screens is left for the admin. Nothing is changed, so nothing to undo.
     */
    public function test_the_looking_a_thing_asks_for_is_done_by_ds_axis_and_written_up(): void
    {
        $i = $this->thing(['title' => 'Find and remove robot or broken visits from Google Analytics', 'area' => 'analytics',
            'what' => "1. In GA4, open Reports > Engagement > Landing page. Look at '(not set)', /blog/palay-drawing and /nutrient-deficiencies/celery-nutrient-deficiency. 2. Check that the GA tag loads on those pages. 3. Add your own office or team IP address under Admin > Data streams > Define internal traffic. 4. Look at the Direct visits by country and device to spot robot traffic.",
            'why' => "There are 30 '(not set)' visits at 1.7 seconds, 15 palay-drawing visits at 0 seconds and 10 celery visits at 0.1 seconds."]);
        $this->assertSame(['ga'], AccountWork::about($i));
        $this->lookRows = [
            'landingPage' => [['(not set)', 30, 1.7, 0.03], ['/blog/palay-drawing', 15, 0, 0], ['/nutrient-deficiencies/celery-nutrient-deficiency', 10, 0.1, 0], ['/', 400, 62.5, 0.71]],
            'country,deviceCategory' => [['United States', 'desktop', 310, 0.4], ['Philippines', 'mobile', 150, 48.2]],
        ];
        $this->pages = [
            'https://anee.io/blog/palay-drawing' => '<html><head><script async src="https://www.googletagmanager.com/gtag/js?id=G-TEST123"></script></head><body>Palay</body></html>',
            'https://anee.io/nutrient-deficiencies/celery-nutrient-deficiency' => '<html><head><title>Celery</title></head><body>No tag here</body></html>',
        ];
        $look = fn (array $o) => self::op($o['op'] ?? 'ga_look', $o);
        $internal = ['In Google Analytics open Admin > Data streams > anee.io > Configure tag settings > Show more > Define internal traffic > Create: name "Office", IP address equals your office address.', 'Then Admin > Data filters > Internal Traffic: set it to Testing, and to Active after a few days.'];
        $this->claude = function ($in) use ($look, $internal) {
            if (isset($in['looks'])) {   // the second pass: what the looks show
                return ['found' => ['The 30 "(not set)" visits last 1.7 seconds: those are hits without a page, typical of robots.', '/blog/palay-drawing has the Google tag; the celery page does not, so its visits are not measured properly.', 'Direct visits from the United States on desktop (310) stay 0.4 seconds: robot traffic.'], 'forYou' => $internal];
            }

            return ['handles' => 'part', 'summary' => 'DS AXIS looks at the reports and the pages.', 'why' => 'Internal traffic is only on Google\'s screens.', 'forYou' => array_merge(['Open Reports > Engagement > Landing page and look at (not set).'], $internal), 'ops' => [
                $look(['label' => 'landing pages: visits and time', 'dimensions' => ['landingPage'], 'metrics' => ['sessions', 'averageSessionDuration', 'engagementRate']]),
                $look(['label' => 'Direct visits by country and device', 'dimensions' => ['country', 'deviceCategory'], 'metrics' => ['sessions', 'averageSessionDuration'], 'filter' => ['field' => 'sessionDefaultChannelGroup', 'match' => 'equals', 'value' => 'Direct'], 'days' => '90']),
                $look(['label' => 'who signed in', 'dimensions' => ['userId'], 'metrics' => ['sessions']]),   // not on the list: never asked
                $look(['op' => 'site_tag_check', 'label' => 'the tag on the two pages', 'urls' => ['/blog/palay-drawing', 'https://anee.io/nutrient-deficiencies/celery-nutrient-deficiency', 'https://evil.example/x', 'http://169.254.169.254/latest']]),
            ]];
        };

        $this->assertSame(1, AccountWork::work());
        $i->refresh();
        $this->assertSame('person', $i->acctState);
        $this->assertSame($internal, $i->acctSteps['steps']);   // the looking step is gone: DS AXIS did it
        $this->assertCount(3, $i->acctSteps['found']);
        $this->assertSame('Open Google Analytics', $i->acctSteps['open'][0]['label']);
        $this->assertSame(0, SeoAccountChange::count());
        $this->assertSame([], $this->writes());

        // the two reports, as asked; the one with a dimension that is not on the list never reached Google
        $this->assertCount(2, $this->gaReports);
        [$a, $b] = $this->gaReports;
        $this->assertSame([['startDate' => '28daysAgo', 'endDate' => 'yesterday']], $a['dateRanges']);
        $this->assertSame([['name' => 'landingPage']], $a['dimensions']);
        $this->assertSame(['sessions', 'averageSessionDuration', 'engagementRate'], array_column($a['metrics'], 'name'));
        $this->assertSame(['25', [['metric' => ['metricName' => 'sessions'], 'desc' => true]]], [$a['limit'], $a['orderBys']]);
        $this->assertArrayNotHasKey('dimensionFilter', $a);
        $this->assertSame('90daysAgo', $b['dateRanges'][0]['startDate']);
        $this->assertSame(['filter' => ['fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => ['matchType' => 'EXACT', 'value' => 'Direct']]], $b['dimensionFilter']);

        // only the website's own pages were opened
        $this->assertSame(['https://anee.io/blog/palay-drawing', 'https://anee.io/nutrient-deficiencies/celery-nutrient-deficiency'], $this->opened);

        // what the second pass read
        [$system, $in] = end($this->asked);
        $this->assertStringContainsString('only the steps still left for the owner', $system);
        $looks = collect($in['looks'])->keyBy('label');
        $this->assertSame(['(not set)', 30, 1.7, 0.03], array_values($looks['landing pages: visits and time']['result']['rows'][0]));
        $this->assertSame('sessionDefaultChannelGroup equals Direct', $looks['Direct visits by country and device']['result']['filter']);
        $this->assertStringContainsString('not one DS AXIS asks for', $looks['who signed in']['error']);
        $tag = collect($looks['the tag on the two pages']['result'])->keyBy('url');
        $this->assertSame([200, 'G-TEST123', true, true], [$tag['https://anee.io/blog/palay-drawing']['httpStatus'], $tag['https://anee.io/blog/palay-drawing']['streamMeasurementId'], $tag['https://anee.io/blog/palay-drawing']['thatIdInThePage'], $tag['https://anee.io/blog/palay-drawing']['gtagScript']]);
        $this->assertFalse($tag['https://anee.io/nutrient-deficiencies/celery-nutrient-deficiency']['thatIdInThePage']);
        $this->assertSame('not a page of anee.io, not opened', $tag['https://evil.example/x']['result']);
        $this->assertSame('not a page of anee.io, not opened', $tag['http://169.254.169.254/latest']['result']);

        // the page shows it
        $acct = $this->data()[$i->id]['acct'];
        $this->assertSame(['person', 3, 2], [$acct['state'], count($acct['found']), count($acct['steps'])]);
        $this->actingAs($this->admin())->get('/seo-plans?business=anee')->assertOk()->assertSee('What DS AXIS found', false);

        // a thing that is only looking: done by DS AXIS, the findings kept
        $j = $this->thing(['title' => 'Check that the Google Analytics tag is on the palay drawing page']);
        $this->claude = fn ($in) => isset($in['looks']) ? ['found' => ['The Google tag G-TEST123 is on /blog/palay-drawing.'], 'forYou' => []]
            : ['handles' => 'all', 'summary' => '', 'why' => '', 'forYou' => [], 'ops' => [$look(['op' => 'site_tag_check', 'urls' => ['/blog/palay-drawing']])]];
        AccountWork::ask($j);
        AccountWork::work();
        $j->refresh();
        $this->assertSame(['done', SeoPlanItem::DONE, 'DS AXIS'], [$j->acctState, $j->status, $j->doneBy]);
        $this->assertSame(['The Google tag G-TEST123 is on /blog/palay-drawing.'], $j->acctSteps['found']);
        $this->assertStringContainsString('The Google tag G-TEST123 is on /blog/palay-drawing.', $j->note);

        // the write-up fails: the looks are still said, and the steps Claude planned stay
        $k = $this->thing(['title' => 'Look at the Direct visits in Google Analytics', 'what' => 'Then define internal traffic.']);
        $this->claude = function ($in) use ($look) {
            if (isset($in['looks'])) {
                throw new \RuntimeException('Claude is overloaded.');
            }

            return ['handles' => 'part', 'summary' => '', 'why' => '', 'forYou' => ['Define internal traffic in Admin > Data streams.'], 'ops' => [$look(['label' => 'Direct visits', 'dimensions' => ['country'], 'metrics' => ['sessions']])]];
        };
        AccountWork::ask($k);
        AccountWork::work();
        $k->refresh();
        $this->assertSame('person', $k->acctState);
        $this->assertSame(['Define internal traffic in Admin > Data streams.'], $k->acctSteps['steps']);
        $this->assertStringContainsString('DS AXIS looked at Direct visits, but could not write up what it found', $k->acctSteps['found'][0]);
    }

    public function test_website_work_it_finds_goes_to_the_desktop_app_and_the_changes_the_looks_need_are_made(): void
    {
        // 2026-12-24, the user: "why can't ds axis do it if ds axis can code locally using our .exe? ... we want as much as possible less friction"
        $this->gaEnhanced['pageChangesEnabled'] = false;
        $i = $this->thing(['title' => "Find out where the 14 '(not set)' visits in GA4 come from", 'area' => 'analytics', 'impact' => 'high',
            'what' => "In GA4, look at the '(not set)' landing page visits and find out why they have no page."]);
        $this->assertSame(['ga'], AccountWork::about($i));
        $this->lookRows = ['landingPage,hostName' => [['(not set)', 'anee.io', 14, 0]]];
        $this->pages = [
            'https://anee.io/' => '<html><head><script async src="https://www.googletagmanager.com/gtag/js?id=G-TEST123"></script></head><body>Home</body></html>',
            'https://anee.io/dashboard' => '<html><head><title>Dashboard</title></head><body>No tag</body></html>',
        ];
        $look = fn (array $o) => self::op($o['op'] ?? 'ga_look', $o);
        $internal = ['In Google Analytics, open Admin > Data streams > anee.io > Configure tag settings > Show more > Define internal traffic > Create: Rule name Owner, IP address equals OWNER_IP.'];
        $website = [
            ['title' => 'Add the Google tag G-TEST123 to the /dashboard page', 'what' => 'Put the same Google tag (G-TEST123) as on the home page into /dashboard, without send_page_view: false.', 'page' => '/dashboard'],
            ['title' => 'Make /planner open again, or redirect it (301)', 'what' => '/planner gives page not found. Send it to the new planner address with a 301 redirect.', 'page' => 'https://anee.io/planner'],
            ['title' => 'Somewhere else', 'what' => 'Not this site.', 'page' => 'https://evil.example/x'],
        ];
        $this->claude = function ($in) use ($look, $internal, $website) {
            if (isset($in['looks'])) {   // the second pass: what the looks show, with the changes it needs and the website work
                return ['found' => ['All 14 visits had no page view.', 'The home page has the Google tag; /dashboard has none.', '/planner gives page not found.'],
                    'ops' => [self::op('ga_enhanced_on', ['features' => ['page_changes']]), $look(['label' => 'again', 'dimensions' => ['country'], 'metrics' => ['sessions']])],
                    'website' => $website, 'forYou' => $internal, 'leaveOut' => []];
            }

            return ['handles' => 'part', 'summary' => 'DS AXIS looks.', 'why' => '', 'forYou' => [], 'website' => [], 'ops' => [
                $look(['label' => 'where (not set) visits come from', 'dimensions' => ['landingPage', 'hostName'], 'metrics' => ['sessions', 'screenPageViews']]),
                $look(['op' => 'site_tag_check', 'label' => 'the tag on home, planner and dashboard', 'urls' => ['/', '/planner', '/dashboard']]),
            ]];
        };

        $this->assertSame(1, AccountWork::work());
        $i->refresh();

        // the change the looks showed was needed: made, read back, with Undo (never a step for the owner)
        $this->assertSame(['PATCH', 'v1alpha/' . self::STREAM . '/enhancedMeasurementSettings?updateMask=pageChangesEnabled'], array_slice($this->writes()[0], 0, 2));
        $this->assertTrue($this->gaEnhanced['pageChangesEnabled']);
        $this->assertSame(1, SeoAccountChange::count());
        $this->assertCount(1, $this->gaReports, 'the look in the second pass is never asked');

        // the website work: two things of their own for the desktop app, the other site's left out
        $made = SeoPlanItem::where('writtenBy', AccountWork::BY)->orderBy('id')->get();
        $this->assertSame(['Add the Google tag G-TEST123 to the /dashboard page', 'Make /planner open again, or redirect it (301)'], $made->pluck('title')->all());
        $this->assertSame(['https://anee.io/dashboard', 'https://anee.io/planner'], $made->pluck('url')->all());
        $this->assertSame([[$this->b->id, 'technical', 'high', SeoPlanItem::TODO]], $made->map(fn ($m) => [$m->batchId, $m->taskGroup, $m->impact, $m->status])->unique()->values()->all());
        $this->assertStringContainsString("DS AXIS found this while doing \"Find out where the 14 '(not set)' visits in GA4 come from\": All 14 visits had no page view.", $made[0]->why);
        $this->assertSame([], AccountWork::about($made[0]), 'never account work itself');

        // only Google's own screen is left for the owner, with their address put in
        $this->assertSame('person', $i->acctState);
        $this->assertCount(1, $i->acctSteps['steps']);
        $this->assertStringNotContainsString('OWNER_IP', $i->acctSteps['steps'][0]);
        $this->assertSame($made->map(fn ($m) => ['id' => $m->id, 'title' => $m->title])->all(), $i->acctSteps['website']);
        $this->assertStringContainsString('The desktop app does the work on the website, as things of its own in this batch', $i->acctNote);

        // what the second pass was told and asked
        [$system, $in, $schema] = end($this->asked);
        $this->assertStringContainsString('ga_enhanced_on (features)', $system);
        $this->assertStringContainsString('never tell the owner to ask a developer', $system);
        $this->assertFalse($in['accounts']['ga']['enhancedMeasurement']['pageChangesEnabled']);
        $this->assertNotContains('ga_look', $schema['properties']['ops']['items']['properties']['op']['enum']);
        $this->assertSame(['title', 'what', 'page'], $schema['properties']['website']['items']['required']);

        // the desktop app gets the two, as DS AXIS's instruction, and leaves the one that waits for the owner
        $app = collect(DesktopApp::work($this->site->usersId))->flatMap(fn ($x) => $x['code'])->keyBy('itemId');
        $this->assertSame($made->pluck('id')->sort()->values()->all(), $app->keys()->sort()->values()->all());
        $this->assertStringStartsWith('DS AXIS found this work on the website and gives it to you to do in the code: Add the Google tag', $app[$made[0]->id]['ownerNote']);

        // the page shows them
        $data = $this->data();
        $this->assertSame([true, false], [$data[$made[0]->id]['fromAxis'], $data[$i->id]['fromAxis']]);
        $this->assertCount(2, $data[$i->id]['acct']['website']);

        // Try again: the same website work is not made twice
        AccountWork::ask($i);
        AccountWork::work();
        $this->assertSame(2, SeoPlanItem::where('writtenBy', AccountWork::BY)->count());
        $this->assertSame($made->pluck('id')->all(), array_column($i->fresh()->acctSteps['website'], 'id'));

        // nothing left for the owner: the thing is done, and says where the website work went
        $j = $this->thing(['title' => 'Check that the Google Analytics tag is on the palay drawing page']);
        $this->claude = fn ($in) => isset($in['looks'])
            ? ['found' => ['/blog/palay-drawing has no Google tag.'], 'ops' => [], 'website' => [['title' => 'Add the Google tag to /blog/palay-drawing', 'what' => 'G-TEST123', 'page' => '/blog/palay-drawing']], 'forYou' => [], 'leaveOut' => []]
            : ['handles' => 'all', 'summary' => '', 'why' => '', 'forYou' => [], 'website' => [], 'ops' => [$look(['op' => 'site_tag_check', 'urls' => ['/blog/palay-drawing']])]];
        AccountWork::ask($j);
        AccountWork::work();
        $j->refresh();
        $this->assertSame(['done', SeoPlanItem::DONE], [$j->acctState, $j->status]);
        $this->assertStringContainsString('The desktop app does the work on the website: Add the Google tag to /blog/palay-drawing.', $j->note);
        $this->assertSame(3, SeoPlanItem::where('writtenBy', AccountWork::BY)->count());

        // a thing that is only website work is still the desktop app's own (no new thing, no question to the owner)
        $k = $this->thing(['title' => 'Put the Google Analytics tag on every page', 'area' => 'technical', 'taskGroup' => 'technical']);
        $this->claude = fn () => ['handles' => 'none', 'ops' => [], 'forYou' => [], 'website' => [['title' => 'Add the tag to the layout', 'what' => 'x', 'page' => '']], 'summary' => '', 'why' => 'Website work.'];
        AccountWork::ask($k);
        AccountWork::work();
        $this->assertSame('not_mine', $k->fresh()->acctState);
        $this->assertSame(3, SeoPlanItem::where('writtenBy', AccountWork::BY)->count());
        $this->assertContains($k->id, $this->appItems());
    }

    public function test_the_things_left_to_the_admin_before_are_asked_again_by_the_new_rules(): void
    {
        $left = $this->thing(['title' => 'Find the (not set) visits']);
        $left->update(['acctState' => 'person', 'acctTries' => 2, 'acctSteps' => ['steps' => ['Ask your developer to add the tag.'], 'open' => [], 'found' => []]]);
        $done = $this->thing(['title' => 'Count form_submit']);
        $done->update(['acctState' => 'person', 'status' => SeoPlanItem::DONE]);
        (require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_24_500000_seo_manager_website_work_to_the_app.php'))->up();
        $this->assertSame(['asked', 0], [$left->fresh()->acctState, (int) $left->fresh()->acctTries]);
        $this->assertSame('person', $done->fresh()->acctState, 'what is done stays as it is');
    }

    public function test_keywords_a_thing_asks_to_add_are_read_from_ds_axis_own_research(): void
    {
        SeoResearch::create(['usersId' => $this->site->usersId, 'siteId' => $this->site->id, 'trigger' => 'auto', 'status' => SeoResearch::DONE, 'plan' => [], 'summary' => 'Farm searches grow.',
            'report' => ['keywordGaps' => [['keyword' => 'palay planting distance', 'volume' => 320, 'difficulty' => 12]], 'contentPlan' => []], 'delete_status' => 'active']);
        $t = $this->thing(['title' => 'Track the easier keywords from the research', 'what' => 'Add the easy keywords the Ubersuggest research found to the tracked keywords.']);
        $this->assertSame(['keywords'], AccountWork::about($t));
        $this->answer([self::op('kw_track_add', ['keywords' => ['palay planting distance']])]);
        AccountWork::work();
        [$system, $in] = $this->asked[0];
        $this->assertSame('palay planting distance', $in['accounts']['keywords']['research']['keywordGaps'][0]['keyword']);
        $this->assertStringContainsString('Never send the owner to copy keywords from their research', $system);
        $this->assertSame(1, SeoKeyword::where('siteId', $this->site->id)->where('keyword', 'palay planting distance')->count());
    }

    public function test_website_work_goes_back_to_the_desktop_app_and_other_things_cost_no_question(): void
    {
        $tag = $this->thing(['title' => 'Put the Google Analytics tag on every page', 'what' => 'Add the gtag snippet to the layout.', 'area' => 'technical', 'taskGroup' => 'technical']);
        $plain = $this->thing(['title' => 'Add alt text to the pictures', 'what' => 'Describe each picture.', 'area' => 'content']);
        $connect = $this->thing(['title' => 'Connect Google Analytics', 'checkRule' => ['type' => 'ga_connected', 'value' => null], 'taskGroup' => 'setup']);
        $this->assertSame([], AccountWork::about($connect), 'giving DS AXIS access is the admin\'s');
        $this->assertNotContains($tag->id, $this->appItems());
        AccountWork::work();
        $this->assertCount(1, $this->asked, 'only the one that names Google Analytics');
        $this->assertSame('not_mine', $tag->fresh()->acctState);
        $this->assertSame([], $this->writes());
        $this->assertContains($tag->id, $this->appItems(), 'the desktop app does it now');
        $this->assertContains($plain->id, $this->appItems());
        $this->assertNull($plain->fresh()->acctState);
        $this->assertSame(0, AccountWork::work(), 'asked once');
    }

    public function test_what_it_gave_the_desktop_app_comes_back_when_the_app_says_it_is_a_setting_in_the_accounts(): void
    {
        // 2026-12-22: DS AXIS said "website work", the desktop app said "a setting in Google Analytics": nobody did it
        $this->gaKeyEvents = [['name' => 'properties/' . self::PID . '/keyEvents/3', 'eventName' => 'form_submit', 'countingMethod' => 'ONCE_PER_EVENT']];
        $t = $this->thing(['title' => 'Report purchases to Google Analytics when an order is approved', 'what' => 'Send a purchase event and make purchases the goal instead of form submits.']);
        AccountWork::work();
        $this->assertSame('not_mine', $t->fresh()->acctState);
        $this->assertContains($t->id, $this->appItems());
        $this->travel(5)->minutes();
        $t->update(['agentState' => 'not_possible', 'agentAt' => Carbon::now(), 'agentNote' => 'This is a setting in Google Analytics, not in the website\'s code. Make sure "purchase" is marked as a key event; leave form_submit unmarked. '
            . 'The website sends a purchase only if ANALYTICS_API_SECRET is set on the live server.']);
        $brief = $this->data()[$t->id];
        $this->assertSame(['not_mine', 'not_possible', ['ga']], [$brief['acct']['state'], $brief['agent']['state'], $brief['acctAbout']], 'the page shows the button again');

        $this->claude = function ($in) {
            $this->assertStringContainsString('ANALYTICS_API_SECRET', $in['desktopAppSaid']);

            return ['handles' => 'part', 'ops' => [self::op('ga_key_event_add', ['event' => 'purchase']), self::op('ga_key_event_remove', ['event' => 'form_submit'])],
                'forYou' => ['Ask whoever runs the anee.io server to set ANALYTICS_API_SECRET, so the website sends each approved order to Google Analytics.'], 'summary' => 'Purchases count as the goal now.', 'why' => 'The secret is on the server.'];
        };
        $this->assertSame(1, AccountWork::work(), 'taken once more, in the next minute');
        $this->assertStringContainsString('desktopAppSaid, when given', $this->asked[1][0]);
        $this->assertSame([['POST', 'v1beta/properties/' . self::PID . '/keyEvents'], ['DELETE', 'v1beta/properties/' . self::PID . '/keyEvents/3']],
            array_map(fn ($w) => [$w[0], $w[1]], $this->writes()));
        $t->refresh();
        $this->assertSame('person', $t->acctState);
        $this->assertStringContainsString('ANALYTICS_API_SECRET', $t->acctSteps['steps'][0]);
        $this->assertSame(['purchase'], array_column($this->gaKeyEvents, 'eventName'));
        $this->assertSame(0, AccountWork::work(), 'once: no going back and forth');
        $this->assertCount(2, $this->asked);
    }

    public function test_things_left_to_the_admin_before_ds_axis_could_look_are_asked_again(): void
    {
        $this->travelTo(Carbon::parse('2026-12-22 07:40:00', 'Asia/Manila'));
        $old = $this->thing(['title' => 'Find and remove robot or broken visits from Google Analytics', 'acctState' => 'person', 'acctAt' => Carbon::now(), 'acctSteps' => ['steps' => ['Open Reports > Engagement > Landing page.'], 'open' => []]]);
        $found = $this->thing(['title' => 'Look at Direct visits in Google Analytics', 'acctState' => 'person', 'acctAt' => Carbon::now(), 'acctSteps' => ['steps' => ['x'], 'open' => [], 'found' => ['1 robot']]]);
        $done = $this->thing(['title' => 'Mark sign_up as a key event in Google Analytics', 'acctState' => 'person', 'acctAt' => Carbon::now(), 'status' => SeoPlanItem::DONE]);
        $this->travelTo(Carbon::parse('2026-12-22 09:00:00', 'Asia/Manila'));
        $new = $this->thing(['title' => 'Define internal traffic in Google Analytics', 'acctState' => 'person', 'acctAt' => Carbon::now(), 'acctSteps' => ['steps' => ['x'], 'open' => []]]);

        $m = require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_22_600000_seo_manager_accounts_look_again.php');
        $m->up();
        $this->assertSame(['asked', 'person', 'person', 'person'], [$old->fresh()->acctState, $found->fresh()->acctState, $done->fresh()->acctState, $new->fresh()->acctState]);
        $m->down();
        $this->assertSame('asked', $old->fresh()->acctState);
    }

    public function test_only_the_listed_changes_with_sound_values_reach_google(): void
    {
        $t = $this->thing(['title' => 'Add key events in Google Analytics']);
        $this->answer([
            self::op('ga_key_event_add', ['event' => 'form submit!']),
            self::op('ga_event_rule_add', ['event' => 'lead', 'conditions' => [['field' => 'Page Location', 'match' => 'contains', 'value' => '/x']]]),
            self::op('ga_event_rule_add', ['event' => 'lead2', 'conditions' => []]),
            ['op' => 'ga_delete_property'] + self::op('ga_key_event_add'),
        ]);
        AccountWork::work();
        $this->assertSame([], $this->writes());
        $t->refresh();
        $this->assertSame('failed', $t->acctState);
        $this->assertStringContainsString('"form submit!" is not an event name Google Analytics takes', $t->acctNote);
        $this->assertStringContainsString('A condition for "lead" was not one Google Analytics takes', $t->acctNote);
        $this->assertStringContainsString('"lead2" needs at least one condition', $t->acctNote);

        // the button: own sites only, a key first, not twice
        $theirs = SeoSite::create(['usersId' => $this->admin('other@example.test')->id, 'businessKey' => 'anee', 'name' => 'x', 'url' => 'https://x.example', 'host' => 'x.example', 'delete_status' => 'active']);
        $tb = SeoPlanBatch::create(['usersId' => $theirs->usersId, 'businessKey' => 'anee', 'planId' => 2, 'number' => 1, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
        $their = SeoPlanItem::create(['usersId' => $theirs->usersId, 'planId' => 2, 'batchId' => $tb->id, 'siteId' => $theirs->id, 'itemOrder' => 1, 'title' => 'Mark x as a key event in Google Analytics', 'area' => 'goals', 'what' => 'x', 'issueIds' => [], 'checkRule' => ['type' => 'none', 'value' => null], 'taskGroup' => 'goals', 'impact' => 'low', 'effort' => 'small', 'writtenBy' => 'ai', 'status' => 'todo', 'delete_status' => 'active']);
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $their->id, 'act' => 'acct-do'])->assertNotFound();
        $this->assertNull($their->fresh()->acctState);
        $this->actingAs($this->admin('other@example.test'))->postJson('/seo-plans-item', ['id' => $their->id, 'act' => 'acct-do'])->assertStatus(422)->assertJsonPath('message', 'Add your Claude API key in SEO Manager > Settings first: the AI reads what to change.');
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $t->id, 'act' => 'acct-do'])->assertOk();
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $t->id, 'act' => 'acct-do'])->assertOk()->assertJsonPath('message', 'DS AXIS is on it already.');
        $other = SeoAccountChange::create(['usersId' => $theirs->usersId, 'siteId' => $theirs->id, 'service' => 'axis', 'op' => 'kw_track_add', 'label' => 'x', 'after' => ['ids' => []], 'delete_status' => 'active']);
        $this->actingAs($this->admin())->postJson('/seo-plans-account', ['id' => $other->id])->assertNotFound();
    }

    public function test_the_page_offers_it_and_the_migration_goes_both_ways(): void
    {
        $t = $this->thing(['title' => 'Count form_submit as a key event in Google Analytics']);
        $this->actingAs($this->admin())->get('/seo-plans?business=anee')->assertOk()->assertSee('seo-plans-account', false)->assertSee('data-acct-undo', false);
        $this->assertSame(['ga'], $this->data()[$t->id]['acctAbout']);
        $this->assertNull($this->data()[$t->id]['acct']);

        $m = require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_22_500000_seo_manager_work_in_your_accounts.php');
        $m->down();
        $this->assertFalse(Schema::hasTable('seo_account_changes'));
        $this->assertFalse(Schema::hasColumn('seo_plan_items', 'acctState'));
        AccountWork::forget();
        $this->assertFalse(AccountWork::holds($t->fresh()));
        $this->assertSame(0, AccountWork::work());
        $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee&batchId=' . $this->b->id)->assertOk();
        $m->up();
        $m->up();
        AccountWork::forget();
        $this->assertTrue(Schema::hasColumn('seo_plan_items', 'acctSteps'));
        $this->assertTrue(AccountWork::holds($t->fresh()));
    }

    public function test_robot_visits_it_finds_are_left_out_of_its_own_numbers_and_the_steps_fit(): void
    {
        // the admin's address, from the Action plan (Cloudflare's header); a private one is never kept
        $this->actingAs($this->admin())->withHeaders(['CF-Connecting-IP' => '10.0.0.8'])->getJson('/seo-plans-data?business=anee&batchId=' . $this->b->id)->assertOk();
        $this->assertNull(SeoSetting::for($this->site->usersId)->ownerIp);
        $this->actingAs($this->admin())->withHeaders(['CF-Connecting-IP' => '203.0.113.7'])->getJson('/seo-plans-data?business=anee&batchId=' . $this->b->id)->assertOk();
        $this->assertSame('203.0.113.7', SeoSetting::for($this->site->usersId)->ownerIp);

        $i = $this->thing(['title' => 'Find and remove robot or broken visits from Google Analytics', 'area' => 'analytics',
            'what' => '1. Look at the Direct visits by country and device. 2. Add your office IP address under Define internal traffic.']);
        $this->lookRows = ['country,browser,deviceCategory' => [['China', 'Android Webview', 'mobile', 112, 0, 0], ['China', 'Chrome', 'desktop', 66, 0, 0], ['Philippines', 'Chrome', 'mobile', 42, 21, 169]]];
        $look = self::op('ga_look', ['label' => 'Direct visits by country, browser and device', 'dimensions' => ['country', 'browser', 'deviceCategory'], 'metrics' => ['sessions', 'engagedSessions', 'averageSessionDuration'],
            'filter' => ['field' => 'sessionDefaultChannelGroup', 'match' => 'equals', 'value' => 'Direct']]);
        $cond = fn ($dim, $value) => ['dim' => $dim, 'value' => $value];
        $this->claude = function ($in) use ($look, $cond) {
            if (isset($in['looks'])) {
                return ['found' => ['China mobile visits on Android Webview (112) and China desktop Chrome (66) had no engaged visits: robots.', 'Your real visitors are in the Philippines.'],
                    'forYou' => [
                        'Find your office\'s public IP address: on the office internet, search Google for "what is my IP" and copy the number shown.',
                        'In Google Analytics, go to Admin > Data streams > anee.io > Configure tag settings > Show more > Define internal traffic > Create: name Office, Match type "IP address equals", Value OWNER_IP.',
                        'Then Admin > Data filters > Internal Traffic: set it to Active and Save.',
                        'Optional: in Google Tag Manager, click Preview, open https://anee.io/blog/palay-drawing and check that the Google Analytics tag shows under "Tags Fired".',
                    ],
                    'leaveOut' => [
                        ['conditions' => [$cond('country', 'China'), $cond('browser', 'Android Webview')], 'why' => '112 visits, 0 engaged'],
                        ['conditions' => [$cond('country', 'China'), $cond('browser', 'Chrome'), $cond('deviceCategory', 'desktop')], 'why' => '66 visits, 0 engaged'],
                        ['conditions' => [$cond('browser', 'Android Webview'), $cond('country', 'China')], 'why' => 'the same group again'],
                        ['conditions' => [$cond('country', 'Philippines'), $cond('browser', 'Chrome')], 'why' => 'never'],
                        ['conditions' => [$cond('browser', 'Chrome')], 'why' => 'too wide alone'],
                        ['conditions' => [$cond('country', '(not set)')], 'why' => 'too wide alone'],
                        ['conditions' => [$cond('userId', 'x'), $cond('country', 'China')], 'why' => 'not a dimension DS AXIS takes'],
                    ]];
            }

            return ['handles' => 'part', 'summary' => 'DS AXIS looks at the visits.', 'why' => '', 'forYou' => [], 'ops' => [$look]];
        };

        $this->assertSame(1, AccountWork::work());
        $i->refresh();
        $this->assertSame('person', $i->acctState);

        // left out of DS AXIS's own numbers, as one change with Undo
        $groups = LeaveOut::groups($this->site->fresh());
        $this->assertSame(['Country China + Browser Android Webview', 'Country China + Browser Chrome + Device category desktop'], array_map([LeaveOut::class, 'label'], $groups));
        $c = SeoAccountChange::sole();
        $this->assertSame(['axis', 'ga_leave_out'], [$c->service, $c->op]);
        $this->assertStringStartsWith('DS AXIS leaves these robot visits out of its own numbers now: Country China + Browser Android Webview; ', $c->label);
        $this->assertSame([], $this->writes(), 'nothing changed in Google Analytics');

        // the steps: Google's own filter with the same conditions first, the address filled in, no look-up, no check of what DS AXIS saw
        $steps = $i->acctSteps['steps'];
        $this->assertStringContainsString('Admin > Data filters > Create filter > Custom condition traffic', $steps[0]);
        $this->assertStringContainsString('filter 1: Country exactly matches "China" AND Browser exactly matches "Android Webview"; filter 2: Country exactly matches "China" AND Browser exactly matches "Chrome" AND Device category exactly matches "desktop"', $steps[1]);
        $this->assertStringContainsString('Testing', $steps[2]);
        $this->assertStringContainsString('Active', $steps[3]);
        $this->assertCount(6, $steps);
        $this->assertStringContainsString('Value 203.0.113.7 (the address you last used DS AXIS from, on ', $steps[4]);
        $this->assertStringNotContainsString('OWNER_IP', implode(' ', $steps));
        $this->assertStringNotContainsString('what is my IP', implode(' ', $steps));
        $this->assertStringNotContainsString('Tags Fired', implode(' ', $steps));

        // the address never went to Claude; Claude was told how to write it and about the groups
        $this->assertStringNotContainsString('203.0.113.7', json_encode($this->asked));
        [$system1] = $this->asked[0];
        [$system2, $in2, $schema2] = end($this->asked);
        $this->assertStringContainsString('write OWNER_IP exactly', $system1);
        $this->assertStringContainsString('leaveOut: the groups of visits the looks show are robots', $system2);
        $this->assertSame(array_keys(LeaveOut::DIMS), $schema2['properties']['leaveOut']['items']['properties']['conditions']['items']['properties']['dim']['enum']);
        $this->assertSame([], $in2['robotVisitsDsAxisLeavesOutAlready']);

        // Goals and the check ask Google without them; the looking still sees every visit
        $this->gaReports = [];
        $this->actingAs($this->admin())->getJson('/seo-goals-data?siteId=' . $this->site->id)->assertOk()
            ->assertJsonPath('data.ga.leftOut', ['Country China + Browser Android Webview', 'Country China + Browser Chrome + Device category desktop']);
        $this->assertNotEmpty($this->gaReports);
        $f = fn ($dim, $v) => ['filter' => ['fieldName' => $dim, 'stringFilter' => ['matchType' => 'EXACT', 'value' => $v]]];
        $not = ['notExpression' => ['orGroup' => ['expressions' => [
            ['andGroup' => ['expressions' => [$f('country', 'China'), $f('browser', 'Android Webview')]]],
            ['andGroup' => ['expressions' => [$f('country', 'China'), $f('browser', 'Chrome'), $f('deviceCategory', 'desktop')]]],
        ]]]];
        foreach ($this->gaReports as $body) {
            $this->assertSame($not, $body['dimensionFilter']);
        }
        $this->gaReports = [];
        $google = \App\Modules\SeoManager\Services\Google::for(SeoSetting::for($this->site->usersId))->leavingOut($groups);
        $google->gaReport(self::PID, '28daysAgo', 'yesterday', ['landingPage'], ['sessions'], 10, null, ['fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => ['matchType' => 'EXACT', 'value' => 'Direct']]);
        $this->assertSame(['andGroup' => ['expressions' => [$f('sessionDefaultChannelGroup', 'Direct'), $not]]], $this->gaReports[0]['dimensionFilter']);

        // asked again: the groups are there already, the steps for Google's filter stay, nothing is added twice
        AccountWork::ask($i);
        AccountWork::work();
        $i->refresh();
        $this->assertSame(1, SeoAccountChange::count());
        $this->assertStringContainsString('Custom condition traffic', $i->acctSteps['steps'][0]);
        [, $in3] = end($this->asked);
        $this->assertCount(2, $in3['robotVisitsDsAxisLeavesOutAlready']);

        // Undo: they count in DS AXIS's numbers again
        $this->actingAs($this->admin())->postJson('/seo-plans-account', ['id' => $c->id])->assertOk();
        $this->assertSame([], LeaveOut::groups($this->site->fresh()));
        $this->assertNotNull($c->fresh()->undoneAt);
        $this->assertSame('undone', $i->fresh()->acctState);
    }

    public function test_things_with_internal_traffic_or_tag_checks_are_asked_again_and_the_migration_goes_both_ways(): void
    {
        $old = $this->thing(['title' => 'Find and remove robot or broken visits from Google Analytics', 'acctState' => 'person', 'acctAt' => Carbon::now(),
            'acctSteps' => ['steps' => ['Find your office\'s public IP address: search Google for "what is my IP".', 'Admin > Define internal traffic > Create.'], 'open' => [], 'found' => ['robots']]]);
        $tag = $this->thing(['title' => 'Check the tag', 'acctState' => 'person', 'acctAt' => Carbon::now(), 'acctSteps' => ['steps' => ['In Tag Manager click Preview and look under "Tags Fired".'], 'open' => []]]);
        $other = $this->thing(['title' => 'Link Search Console', 'acctState' => 'person', 'acctAt' => Carbon::now(), 'acctSteps' => ['steps' => ['Admin > Product links > Search Console links > Link.'], 'open' => []]]);
        $done = $this->thing(['title' => 'Define internal traffic', 'acctState' => 'person', 'acctAt' => Carbon::now(), 'status' => SeoPlanItem::DONE, 'acctSteps' => ['steps' => ['Define internal traffic.'], 'open' => []]]);

        $m = require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_22_700000_seo_manager_leave_out_robots.php');
        $m->up();
        $this->assertSame(['asked', 'asked', 'person', 'person'], [$old->fresh()->acctState, $tag->fresh()->acctState, $other->fresh()->acctState, $done->fresh()->acctState]);

        $m->down();
        $this->assertFalse(Schema::hasColumn('seo_sites', 'gaLeaveOut'));
        $this->assertFalse(Schema::hasColumn('seo_settings', 'ownerIp'));
        LeaveOut::forget();
        $this->assertSame([], LeaveOut::groups($this->site->fresh()));
        $this->actingAs($this->admin())->withHeaders(['CF-Connecting-IP' => '203.0.113.7'])->getJson('/seo-plans-data?business=anee&batchId=' . $this->b->id)->assertOk();
        $m->up();
        $m->up();
        LeaveOut::forget();
        $this->assertTrue(Schema::hasColumn('seo_sites', 'gaLeaveOut'));
        $this->assertTrue(LeaveOut::ready());
    }
}
