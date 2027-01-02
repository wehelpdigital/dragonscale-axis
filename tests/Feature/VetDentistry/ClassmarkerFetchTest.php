<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdCmResult;
use App\Modules\VetDentistry\Models\VdCmSetting;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerApi;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerError;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerFetch;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerWorker;
use App\Modules\VetDentistry\Services\VdWork;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Reading ClassMarker: signed calls, every page, what is covered, the hourly limit and the worker. */
class ClassmarkerFetchTest extends ClassmarkerTestCase
{
    private const RESULTS = 'https://api.classmarker.com/v1/links/recent_results.json*';

    private function query(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

        return $q;
    }

    public function test_every_page_is_read_signed_and_kept_once(): void
    {
        $this->keys();
        $decStart = $this->at('2026-12-01 00:00:00');
        $a = $this->cmResult(['first' => 'Ann', 'time_finished' => $this->at('2026-12-02 10:00')]);
        $b = $this->cmResult(['first' => 'Ben', 'time_finished' => $this->at('2026-12-10 10:00')]);
        $c = $this->cmResult(['first' => 'Cal', 'time_finished' => $this->at('2027-01-02 10:00'), 'test_id' => 1939498, 'link_id' => 1218372]);
        $server = $this->at('2027-01-04 20:59');
        Http::fake([self::RESULTS => Http::sequence()
            ->push($this->cmPage([$a, $b], true, $b['time_finished']))
            ->push($this->cmPage([$c], false, $c['time_finished'], $server))
            ->push($this->cmPage([$c], false, $c['time_finished'], $server + 60))]);

        $r = ClassmarkerFetch::run();
        $this->assertSame(['pages' => 2, 'saved' => 3, 'new' => 3, 'more' => false], array_intersect_key($r, ['pages' => 1, 'saved' => 1, 'new' => 1, 'more' => 1]));
        $this->assertSame(3, VdCmResult::count());
        $ann = VdCmResult::where('firstName', 'Ann')->first();
        $this->assertSame([522025, 189947, 'Texas', '12345', 'Veterinarian', '85.00'], [$ann->testId, $ann->linkId, $ann->extraInfo, $ann->extraInfo2, $ann->extraInfo3, $ann->percentage]);

        $sent = Http::recorded()->map(fn ($pair) => $pair[0])->values();
        $this->assertCount(2, $sent);
        $first = $this->query($sent[0]);
        // the first read starts at the start of the previous month (New York), 200 a page, signed with sha256
        $this->assertSame([(string) $decStart, '200', 'cm-test-key-0001'], [$first['finishedAfterTimestamp'], $first['limit'], $first['api_key']]);
        $this->assertSame(hash('sha256', 'cm-test-key-0001cm-test-secret-0002' . $first['timestamp']), $first['signature']);
        $this->assertStringNotContainsString('cm-test-secret-0002', $sent[0]->url());
        $this->assertSame((string) $b['time_finished'], $this->query($sent[1])['finishedAfterTimestamp']);
        $this->assertSame('sha256', VdCmSetting::get('api.signature'));

        $st = ClassmarkerFetch::state();
        $this->assertSame([$decStart, $server, $c['time_finished'], null], [$st['from'], $st['upTo'], $st['cursor'], $st['runFrom']]);
        $this->assertSame(['full' => true, 'note' => null], ClassmarkerFetch::coverage('2026-12'));
        $this->assertFalse(ClassmarkerFetch::coverage('2026-11')['full']);
        $this->assertFalse(ClassmarkerFetch::coverage('2027-01')['full']);

        // next time: from where it ended; the same result again is not a second row
        $again = ClassmarkerFetch::run();
        $this->assertSame([1, 1, 0], [$again['pages'], $again['saved'], $again['new']]);
        $this->assertSame((string) $c['time_finished'], $this->query(Http::recorded()->last()[0])['finishedAfterTimestamp']);
        $this->assertSame(3, VdCmResult::count());
        $this->assertSame(3, ClassmarkerApi::callsThisHour());
    }

    public function test_a_month_further_back_is_read_from_its_start_but_never_past_three_months(): void
    {
        $this->keys();
        Http::fake([self::RESULTS => Http::response($this->cmPage([], false, null, $this->at('2027-01-04 20:00')))]);
        ClassmarkerFetch::run();
        $this->assertSame($this->at('2026-12-01 00:00:00'), ClassmarkerFetch::state()['from']);

        ClassmarkerFetch::run($this->at('2026-11-01 00:00:00'));
        $this->assertSame((string) $this->at('2026-11-01 00:00:00'), $this->query(Http::recorded()->last()[0])['finishedAfterTimestamp']);
        $this->assertTrue(ClassmarkerFetch::coverage('2026-11')['full']);

        // August is more than 3 months back: ClassMarker is asked from its oldest time only
        ClassmarkerFetch::run($this->at('2026-08-01 00:00:00'));
        $asked = (int) $this->query(Http::recorded()->last()[0])['finishedAfterTimestamp'];
        $this->assertSame(ClassmarkerFetch::earliest(), $asked);
        $this->assertGreaterThan($this->at('2026-10-01 00:00:00'), $asked);
        $cover = ClassmarkerFetch::coverage('2026-08');
        $this->assertFalse($cover['full']);
    }

    public function test_the_hourly_limit_is_kept_and_classmarkers_wait_is_obeyed(): void
    {
        $this->keys();
        $until = Carbon::now()->timestamp + 1800;
        Http::fake([self::RESULTS => Http::sequence()
            ->push($this->cmError('rateLimitExceeded', 'Too many', ['next_request_after' => $until]))
            ->push($this->cmPage([]))]);
        try {
            ClassmarkerFetch::run();
            $this->fail('a rate limit should stop the fetch');
        } catch (ClassmarkerError $e) {
            $this->assertSame(['rate', $until], [$e->reason, $e->retryAt]);
            $this->assertStringContainsString('30 calls an hour', $e->getMessage());
        }
        $this->assertSame($until, VdCmSetting::int('api.waitUntil'));
        $this->assertNotNull(ClassmarkerFetch::state()['error']);
        $this->assertNotNull(ClassmarkerFetch::state()['runFrom']); // it goes on later from the same place

        // until then nothing is sent
        try {
            ClassmarkerFetch::run();
            $this->fail('the wait should stop the fetch');
        } catch (ClassmarkerError $e) {
            $this->assertSame('rate', $e->reason);
            $this->assertStringContainsString('asked us to wait', $e->getMessage());
        }
        Http::assertSentCount(1);
        $this->travel(31)->minutes();
        ClassmarkerFetch::run();
        Http::assertSentCount(2);
        $this->assertNull(ClassmarkerFetch::state()['runFrom']);
    }

    public function test_our_own_count_stops_before_classmarker_would(): void
    {
        $this->keys();
        $now = Carbon::now()->timestamp;
        VdCmSetting::put('api.calls', json_encode(array_merge(range($now - 3000, $now - 3000 + 27), [$now - 7200])));
        Http::fake();
        $this->assertSame(28, ClassmarkerApi::callsThisHour());
        $this->assertSame($now - 3000 + 3600, ClassmarkerApi::nextCallAt());
        try {
            ClassmarkerFetch::run();
            $this->fail('28 calls in the hour should stop the fetch');
        } catch (ClassmarkerError $e) {
            $this->assertSame('rate', $e->reason);
        }
        Http::assertNothingSent();
    }

    public function test_a_key_that_refuses_sha256_is_tried_once_with_the_old_md5(): void
    {
        $this->keys();
        Http::fake([self::RESULTS => Http::sequence()
            ->push($this->cmError('apiKeyAuthFail', 'Bad signature'))
            ->push($this->cmPage([]))
            ->push($this->cmPage([]))]);
        ClassmarkerFetch::run();
        $sent = Http::recorded()->map(fn ($pair) => $this->query($pair[0]))->values();
        $this->assertSame(hash('sha256', 'cm-test-key-0001cm-test-secret-0002' . $sent[0]['timestamp']), $sent[0]['signature']);
        $this->assertSame(md5('cm-test-key-0001cm-test-secret-0002' . $sent[1]['timestamp']), $sent[1]['signature']);
        $this->assertSame('md5', VdCmSetting::get('api.signature'));
        ClassmarkerFetch::run();
        $this->assertSame(md5('cm-test-key-0001cm-test-secret-0002' . $this->query(Http::recorded()->last()[0])['timestamp']), $this->query(Http::recorded()->last()[0])['signature']);
    }

    public function test_a_wrong_key_says_so_plainly(): void
    {
        $this->keys();
        VdCmSetting::put('api.signature', 'sha256');
        Http::fake([self::RESULTS => Http::response($this->cmError('apiKeyAuthFail', 'Bad signature'))]);
        try {
            ClassmarkerFetch::run();
            $this->fail('should throw');
        } catch (ClassmarkerError $e) {
            $this->assertSame('auth', $e->reason);
            $this->assertSame('ClassMarker did not accept the API key and secret. Check both in Settings.', $e->getMessage());
        }
        Http::assertSentCount(1);

        VdCmSetting::put('api.key', null, true);
        $this->expectException(ClassmarkerError::class);
        ClassmarkerFetch::run();
    }

    public function test_a_report_reads_what_is_missing_at_most_every_ten_minutes(): void
    {
        $this->assertStringContainsString('API key', (string) ClassmarkerFetch::ensure('2026-12'));
        $this->keys();
        Http::fake([self::RESULTS => Http::response($this->cmPage([$this->cmResult()], false, null, $this->at('2027-01-04 20:00')))]);
        $this->assertNull(ClassmarkerFetch::ensure('2026-12'));
        $this->assertSame(1, VdCmResult::count());
        $this->assertNull(ClassmarkerFetch::ensure('2026-12')); // covered: nothing sent
        Http::assertSentCount(1);
        $this->assertSame('This month is not over yet.', ClassmarkerFetch::ensure('2027-01')); // read a minute ago
        Http::assertSentCount(1);
        $this->travel(11)->minutes();
        ClassmarkerFetch::ensure('2027-01');
        Http::assertSentCount(2);
    }

    public function test_after_a_problem_pages_do_not_ask_classmarker_again_for_ten_minutes(): void
    {
        $this->keys();
        VdCmSetting::put('api.signature', 'sha256');
        Http::fake([self::RESULTS => Http::response($this->cmError('apiKeyInactive', 'Inactive'))]);
        $this->assertStringContainsString('switched off in ClassMarker', (string) ClassmarkerFetch::ensure('2026-12'));
        $this->assertStringContainsString('switched off in ClassMarker', (string) ClassmarkerFetch::ensure('2026-12'));
        Http::assertSentCount(1);
        $this->travel(11)->minutes();
        ClassmarkerFetch::ensure('2026-12');
        Http::assertSentCount(2);
        // and the worker waits an hour
        $this->assertSame('', ClassmarkerWorker::minute(Carbon::now()));
        Http::assertSentCount(2);
    }

    public function test_the_worker_reads_about_once_a_day_and_is_cheap_otherwise(): void
    {
        Http::fake([self::RESULTS => Http::response($this->cmPage([$this->cmResult()], false, null, $this->at('2027-01-04 20:00')))]);
        $this->assertSame('', ClassmarkerWorker::minute(Carbon::now()));       // no key: nothing
        $this->keys();
        $this->assertStringContainsString('1 result(s) read', ClassmarkerWorker::minute(Carbon::now()));
        $this->assertSame('', ClassmarkerWorker::minute(Carbon::now()->addMinute()));  // done today
        Http::assertSentCount(1);
        $this->travel(21)->hours(); // 7 AM in Manila the next day
        $this->assertStringContainsString('read', VdWork::run(null, ['classmarker'])['classmarker']);
        Http::assertSentCount(2);

        VdCmSetting::put('fetch.auto', '0');
        $this->travel(2)->days();
        $this->assertSame('', ClassmarkerWorker::minute(Carbon::now()));
        Http::assertSentCount(2);
    }

    public function test_a_fetch_that_stops_halfway_goes_on_next_minute(): void
    {
        $this->keys();
        $pages = [];
        for ($i = 1; $i <= 4; $i++) {
            $r = $this->cmResult(['time_finished' => $this->at('2026-12-0' . $i . ' 10:00')]);
            $pages[] = $this->cmPage([$r], $i < 4, $r['time_finished'], $this->at('2027-01-04 20:00'));
        }
        Http::fake([self::RESULTS => Http::sequence($pages)]);
        $said = ClassmarkerWorker::minute(Carbon::now());
        $this->assertStringContainsString('more next minute', $said);
        $this->assertSame(3, VdCmResult::count());
        $this->assertNotNull(ClassmarkerFetch::state()['runFrom']);
        $this->assertFalse(ClassmarkerFetch::coverage('2026-12')['full']);
        ClassmarkerWorker::minute(Carbon::now()->addMinute());
        $this->assertSame(4, VdCmResult::count());
        $this->assertNull(ClassmarkerFetch::state()['runFrom']);
        $this->assertTrue(ClassmarkerFetch::coverage('2026-12')['full']);
    }
}
