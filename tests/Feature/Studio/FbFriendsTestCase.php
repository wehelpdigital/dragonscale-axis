<?php

namespace Tests\Feature\Studio;

use App\Models\FbfBatch;
use App\Models\FbfPerson;
use App\Models\FbfScan;
use App\Models\FbfSetting;
use App\Models\StudioFbGroup;
use App\Models\StudioSetting;
use App\Models\StudioShareSetting;
use App\Services\FbFriends\FbFriends;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/** What the Friend finder's tests share: its tables, a paired extension, groups, batches and people. */
abstract class FbFriendsTestCase extends StudioTestCase
{
    protected string $key = '';

    protected string $version = '1.10.0';

    protected int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_12_17_970000_create_fb_friend_finder.php'))->up();
        (require base_path('database/migrations/2026_12_18_200000_fb_friend_finder_batches.php'))->up();
        (require base_path('database/migrations/2026_12_20_500000_fb_friend_finder_influencers_and_friends.php'))->up();
        FbFriends::forget();
    }

    protected function tearDown(): void
    {
        FbFriends::forget();
        parent::tearDown();
    }

    // ------------------------------------------------------------------

    protected function uid(): int
    {
        return (int) $this->admin()->id;
    }

    protected function at(string $when): Carbon
    {
        return Carbon::parse($when, 'Asia/Manila');
    }

    protected function paired(): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->uid());
        $s->update(['dayStart' => '08:00', 'dayEnd' => '21:00', 'groupsLink' => false]);
        $this->travel(-1)->days();
        $this->key = $s->issueAgentToken();
        $this->travelBack();
        $this->travelTo($this->at(self::NOW));

        return $s->fresh();
    }

    protected function api(string $method, string $path, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => $this->version])->json($method, '/api/studio-share/v1' . $path, $body);
    }

    protected function next(): array
    {
        return $this->api('POST', '/next')->assertOk()->json('data');
    }

    protected function report(string $id, bool $ok, array $result = [], array $error = [])
    {
        return $this->api('POST', '/report', array_filter(['taskId' => $id, 'ok' => $ok, 'result' => $result, 'error' => $error], fn ($v) => $v !== []));
    }

    /** A batch running (with every group joined so far), no days off, no warm-up and its own profile read today (each test turns on what it checks). */
    protected function on(array $over = []): FbfSetting
    {
        $s = FbfSetting::for($this->uid());
        $s->forceFill(array_merge(['enabled' => true, 'restDays' => 0, 'warmupDays' => 0, 'selfCheckedAt' => now('Asia/Manila'),
            'startedAt' => now('Asia/Manila')->subDays(30)], $over))->save();
        $this->batch();

        return $s->fresh();
    }

    /** The batch running: made the first time with every group joined so far ($over changes it). */
    protected function batch(array $over = []): FbfBatch
    {
        $b = FbfBatch::where('usersId', $this->uid())->where('status', 'running')->first();
        if ($b) {
            if ($over) {
                $b->forceFill($over)->save();
            }

            return $b->fresh();
        }

        return FbfBatch::create(array_merge([
            'usersId' => $this->uid(), 'name' => 'Test batch', 'goalKind' => 'none', 'lookFor' => 'Farmers with a following',
            'groupIds' => FbFriends::joinedGroups($this->uid())->pluck('id')->map(fn ($v) => (int) $v)->all(),
            'status' => 'running', 'startedAt' => now('Asia/Manila'), 'lastRunAt' => now('Asia/Manila'), 'delete_status' => 'active',
        ], $over));
    }

    protected function group(string $brand = 'aneeio', array $over = []): StudioFbGroup
    {
        $id = (string) (700100 + $this->n++);

        return StudioFbGroup::create(array_merge([
            'usersId' => $this->uid(), 'brandId' => $this->brand($brand)->id, 'name' => 'Group ' . $id, 'url' => 'https://www.facebook.com/groups/' . $id . '/',
            'fbGroupId' => $id, 'status' => 'active', 'membership' => 'member', 'checkedAt' => now('Asia/Manila'), 'delete_status' => 'active',
        ], $over));
    }

    protected function person(array $over = []): FbfPerson
    {
        $n = $this->n++;
        $batch = $over['batchId'] ?? $this->batch()->id;

        return FbfPerson::create(array_merge([
            'usersId' => $this->uid(), 'batchId' => $batch, 'fbKey' => 'person.' . $n, 'profileUrl' => 'https://www.facebook.com/person.' . $n,
            'name' => 'Person ' . $n, 'status' => 'found', 'delete_status' => 'active',
        ], $over));
    }

    protected function claude(string ...$texts): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
        }
        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    /** The group was read for the running batch a day ago, and brought new people: it is not read again for 5 days. */
    protected function readLately(StudioFbGroup $g, int $daysAgo = 1, int $added = 5, ?FbfBatch $b = null): FbfScan
    {
        return FbfScan::create(['usersId' => $this->uid(), 'batchId' => ($b ?? $this->batch())->id, 'groupId' => $g->id, 'status' => 'done', 'peopleAdded' => $added,
            'startedAt' => now('Asia/Manila')->subDays($daysAgo), 'finishedAt' => now('Asia/Manila')->subDays($daysAgo), 'delete_status' => 'active']);
    }

    /** As the admin: make (or change) a batch from the page. */
    protected function saveBatch(array $data)
    {
        return $this->actingAs($this->admin())->postJson(route('fb-friends.batch-save'), array_merge(['name' => 'A batch', 'goalKind' => 'friends', 'goalTarget' => 20], $data));
    }

    /** Past the few minutes the queue keeps between any two steps. */
    protected function later(int $minutes = 8): void
    {
        $this->travelTo(now('Asia/Manila')->addMinutes($minutes));
    }
}
