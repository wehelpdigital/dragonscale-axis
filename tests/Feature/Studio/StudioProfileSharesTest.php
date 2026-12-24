<?php

namespace Tests\Feature\Studio;

use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioSetting;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioProfileShares;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-02: "a browser extension that when a scheduled post is posted in an
 * FB page of the company ... auto shares it with ai content to my fb profile".
 * DS AXIS plans the share and writes the words; the "DS AXIS Facebook Sharer"
 * extension asks for it (/api/studio-share/v1) and reports back.
 */
class StudioProfileSharesTest extends StudioTestCase
{
    private string $key = '';

    private function paired(array $over = []): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->admin()->id);
        $s->update(array_merge(['voice' => 'I am Ana, founder of anee.io. I write in Taglish.', 'delayMin' => 20, 'delayMax' => 90, 'dayStart' => '08:00', 'dayEnd' => '21:00'], $over));
        $this->travel(-1)->days();
        $this->key = $s->issueAgentToken();
        $this->travelBack();
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));

        return $s->fresh();
    }

    /** A post that went live on the company's Facebook Page (and Instagram) $minutesAgo. */
    private function livePost(int $minutesAgo = 5, ?int $brandId = null, string $platform = 'facebook'): StudioPostTarget
    {
        $brandId = $brandId ?? $this->brand()->id;
        $account = $this->account($platform, ['brandId' => $brandId, 'externalId' => $platform . '-' . uniqid()]);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $brandId, 'mediaId' => $this->media('image')->id, 'caption' => 'New: AI tips for farmers every Monday!',
            'scheduledAt' => now('Asia/Manila')->subMinutes($minutesAgo + 1), 'status' => 'published', 'publishedAt' => now('Asia/Manila')->subMinutes($minutesAgo), 'delete_status' => 'active']);

        return StudioPostTarget::create(['postId' => $post->id, 'accountId' => $account->id, 'platform' => $platform, 'status' => 'published',
            'externalId' => '111_222' . $post->id, 'externalUrl' => 'https://www.facebook.com/111_222' . $post->id, 'publishedAt' => now('Asia/Manila')->subMinutes($minutesAgo), 'delete_status' => 'active']);
    }

    private function claude(string ...$texts): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
        }
        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    private function api(string $method, string $path, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => '1.0.0'])->json($method, '/api/studio-share/v1' . $path, $body);
    }

    public function test_a_live_page_post_gets_words_in_the_admins_voice_and_waits_for_their_ok(): void
    {
        $s = $this->paired();
        $this->claude('Proud of this one: libreng AI tips para sa mga magsasaka every Monday. Share mo sa farmer friends mo!');
        $fb = $this->livePost(5);
        $this->livePost(5, null, 'instagram');                              // Instagram: not shared
        $old = $this->livePost(60 * 30);                                    // before the extension was set up
        $other = $this->livePost(5, $this->brand('dragonscalegames')->id);  // a company left out
        $s->update(['brandIds' => [$this->brand()->id]]);

        $this->artisan('studio:run')->assertSuccessful();

        $share = StudioProfileShare::sole();
        $this->assertSame([$fb->id, 'review'], [$share->targetId, $share->status]);
        $this->assertStringStartsWith('Proud of this one', $share->caption);
        $publishedAt = $fb->publishedAt;
        $this->assertTrue($share->dueAt->gte($publishedAt->copy()->addMinutes(20)) && $share->dueAt->lte($publishedAt->copy()->addMinutes(90)), 'a random 20-90 minutes after the Page post');
        Http::assertSent(function (Request $r) {
            $system = (string) $r['system'];
            $user = (string) $r['messages'][0]['content'];

            return str_contains($system, 'PERSONAL Facebook profile') && str_contains($system, 'I am Ana, founder of anee.io')
                && str_contains($system, 'No hashtags') && str_contains($user, "The Page's caption:\nNew: AI tips for farmers every Monday!");
        });
        $this->assertNull(StudioProfileShare::where('targetId', $old->id)->first());
        $this->assertNull(StudioProfileShare::where('targetId', $other->id)->first());

        // not approved yet: the extension gets nothing, even when it is due
        $this->travelTo($share->dueAt->copy()->addMinute());
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);
        $this->actingAs($this->admin())->postJson(route('studio-share.action'), ['id' => $share->id, 'action' => 'approve', 'caption' => 'Proud of this one! Share mo sa farmer friends mo.'])->assertOk();

        $task = $this->api('POST', '/next')->assertOk()->json('data.task');
        $this->assertSame([$share->id, 'share', false, $fb->externalUrl, 'Proud of this one! Share mo sa farmer friends mo.'], [$task['id'], $task['type'], $task['dryRun'], $task['url'], $task['text']]);
        // whose post it is (Facebook's Share buttons say "Share Anee.io's post"): the Page's name, the company's name
        $this->assertSame([$fb->account->name, $this->brand()->name], $task['owner']);
        $this->assertSame('sharing', $share->fresh()->status);
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null); // one at a time

        $this->api('POST', '/report', ['taskId' => $share->id, 'ok' => true, 'result' => ['steps' => ['Pressed it']]])->assertOk();
        $this->assertSame('shared', $share->fresh()->status);
        $this->assertNotNull($share->fresh()->sharedAt);
        $this->assertSame('ok', $s->fresh()->agentState);
    }

    /**
     * 2026-12-24, the user: "when a post is shared to my profile ... add an option to specify the caption as
     * well to my profile, right now it generates caption that it just things but i don't like it."
     * The composer's profileWords: 'mine' (their own words), 'post' (the post's caption) or 'ai' (with a note).
     */
    public function test_the_words_on_the_profile_are_the_admins_own_the_posts_caption_or_the_ais_with_their_note(): void
    {
        $s = $this->paired(['brandIds' => []]);
        $this->claude('Ang saya ng webinar natin! Sali kayo, friends.');
        $mine = $this->livePost(5);
        $mine->update(['options' => ['shareProfile' => true, 'profileWords' => 'mine', 'profileCaption' => "  Proud of the team!\r\nTake a look, friends 👇  "]]);
        $post = $this->livePost(5);
        $post->update(['caption' => 'Facebook only: Webinar on Monday, 7 PM.', 'options' => ['shareProfile' => true, 'profileWords' => 'post']]);
        $ai = $this->livePost(5);
        $ai->update(['options' => ['shareProfile' => true, 'profileWords' => 'ai', 'profileNote' => 'Invite my friends to the webinar']]);
        $empty = $this->livePost(5);
        $empty->update(['options' => ['shareProfile' => true, 'profileWords' => 'mine', 'profileCaption' => '   ']]);

        StudioProfileShares::plan();
        $by = StudioProfileShare::get()->keyBy('targetId');
        $this->assertSame(["Proud of the team!\nTake a look, friends 👇", 'ready'], [$by[$mine->id]->caption, $by[$mine->id]->status], 'their own words go as they wrote them, without waiting for the review');
        $this->assertSame(['Facebook only: Webinar on Monday, 7 PM.', 'ready'], [$by[$post->id]->caption, $by[$post->id]->status], "the Facebook target's own caption");
        $this->assertSame([null, 'writing'], [$by[$ai->id]->caption, $by[$ai->id]->status]);
        $this->assertSame([null, 'writing'], [$by[$empty->id]->caption, $by[$empty->id]->status], 'own words left empty: the AI writes them');

        $post->update(['caption' => null]);
        $this->assertSame('New: AI tips for farmers every Monday!', StudioProfileShares::ownWords($post->fresh()), "no caption of its own: the post's");

        StudioProfileShares::write($by[$ai->id], $s->fresh());
        $this->assertSame('Ang saya ng webinar natin! Sali kayo, friends.', $by[$ai->id]->fresh()->caption);
        Http::assertSent(fn (Request $r) => str_contains((string) $r['messages'][0]['content'], 'What they want these words to say (follow it')
            && str_contains((string) $r['messages'][0]['content'], 'Invite my friends to the webinar'));
        Http::assertSentCount(1);

        // the composer keeps the choice on the target, its words cut to size, an unknown choice dropped
        $fb = $this->account('facebook', ['externalId' => 'fb-composer']);
        $id = $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), ['group' => true, 'caption' => 'Bagong tips!', 'when' => 'later', 'scheduledAt' => '2026-11-26 19:00', 'mediaIds' => [],
            'targets' => [['accountId' => $fb->id, 'options' => ['shareProfile' => true, 'profileWords' => 'mine', 'profileCaption' => str_repeat('a', 2100), 'profileNote' => 'Say hi']]]])->assertOk()->json('data.id');
        $o = StudioPost::findOrFail($id)->targets->first()->options;
        $this->assertSame(['mine', 2000, 'Say hi'], [$o['profileWords'], mb_strlen($o['profileCaption']), $o['profileNote']]);
        $id = $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), ['group' => true, 'caption' => 'Bagong tips!', 'when' => 'later', 'scheduledAt' => '2026-11-26 19:00', 'mediaIds' => [],
            'targets' => [['accountId' => $fb->id, 'options' => ['shareProfile' => true, 'profileWords' => 'whatever']]]])->assertOk()->json('data.id');
        $this->assertArrayNotHasKey('profileWords', (array) StudioPost::findOrFail($id)->targets->first()->options);
    }

    public function test_without_review_it_shares_on_its_own_inside_the_hours_and_the_daily_limit(): void
    {
        $this->paired(['reviewFirst' => false, 'dailyMax' => 1]);
        $this->claude('First words.', 'Second words.');
        $a = $this->livePost(10);
        $b = $this->livePost(8);
        StudioProfileShares::run();
        $this->assertSame(['ready', 'ready'], StudioProfileShare::orderBy('id')->pluck('status')->all());

        StudioProfileShare::query()->update(['dueAt' => now('Asia/Manila')->subMinute()]);
        $first = $this->api('POST', '/next')->json('data.task');
        $this->api('POST', '/report', ['taskId' => $first['id'], 'ok' => true])->assertOk();
        // the day's one share is done: the other moves to tomorrow morning
        $this->assertNull($this->api('POST', '/next')->json('data.task'));
        $later = StudioProfileShare::where('status', 'ready')->sole();
        $this->assertTrue($later->dueAt->isTomorrow() && $later->dueAt->hour >= 8 && $later->dueAt->hour < 21);

        // a share due at night waits for the morning
        $this->travelTo(Carbon::parse('2026-11-25 22:30:00', 'Asia/Manila'));
        $this->assertNull($this->api('POST', '/next')->json('data.task'));
        $this->assertSame(1, StudioProfileShare::where('status', 'shared')->count());
    }

    /**
     * 2026-12-08, the user: a profile share said "Waiting for its time" "but nothing is
     * shared". "Share now" goes at the next check (not held by the day's limit or the
     * hours), and Flows says why a share that is due has not gone yet.
     */
    public function test_share_now_goes_at_the_next_check_and_flows_says_why_a_due_share_waits(): void
    {
        $this->paired(['reviewFirst' => false, 'dailyMax' => 1]);
        $this->claude('First words.', 'Second words.');
        $this->livePost(10);
        $this->livePost(8);
        StudioProfileShares::run();
        StudioProfileShare::query()->update(['dueAt' => now('Asia/Manila')->subMinute()]);
        $first = $this->api('POST', '/next')->json('data.task');
        $this->api('POST', '/report', ['taskId' => $first['id'], 'ok' => true])->assertOk();
        // the day's one share is done: the other moves to tomorrow (its row says when)
        $this->assertNull($this->api('POST', '/next')->json('data.task'));
        $other = StudioProfileShare::where('status', 'ready')->sole();
        $this->assertTrue($other->dueAt->isTomorrow());

        // due, but held back (a check still going): Flows says what the extension was told
        $s = StudioShareSetting::for($this->admin()->id);
        $other->update(['dueAt' => now('Asia/Manila')->subMinutes(5)]);
        Cache::put(StudioGroupShares::key($s, 'busy'), 'gv-1', now()->addMinutes(5));
        $this->assertNull($this->api('POST', '/next')->json('data.task'));
        $flows = $this->actingAs($this->admin())->getJson(route('studio-flows.data', ['brand' => $this->brand()->id]))->assertOk();
        $row = collect($flows->json('data.profile.items'))->firstWhere('id', $other->id);
        $this->assertTrue($row['overdue']);
        $this->assertSame('A check is still going.', $row['held']);
        Cache::forget(StudioGroupShares::key($s, 'busy'));

        // "Share now": it goes at the next check, past the day's limit
        $other->update(['dueAt' => now('Asia/Manila')->addDay()]);
        $this->actingAs($this->admin())->postJson(route('studio-share.action'), ['id' => $other->id, 'action' => 'now'])->assertOk()
            ->assertJsonFragment(['message' => "Shares at the extension's next check (within a minute)."]);
        $task = $this->api('POST', '/next')->json('data.task');
        $this->assertSame($other->id, $task['id']);
        $this->assertSame('sharing', $other->fresh()->status);
        // only once
        $this->api('POST', '/report', ['taskId' => $task['id'], 'ok' => true])->assertOk();
        $this->assertNull($this->api('POST', '/next')->json('data.task'));
    }

    /**
     * 2026-12-10, the user: "Sharing anee.io's Page post to your profile: The post's Share button
     * was not found (page /reel/1171748685317682 ... saw "Share, 0 shares", "Share, 66 shares")".
     * Extension 1.5.1 finds a reel's Share button; a reel's share waits for it (the others go).
     */
    public function test_a_reels_share_waits_for_an_extension_that_can_share_reels(): void
    {
        $this->paired(['reviewFirst' => false]);
        $as = fn (string $v) => $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => $v]);
        $reelPost = $this->livePost(40);
        $reelPost->update(['externalUrl' => 'https://www.facebook.com/reel/1171748685317682']);
        $photoPost = $this->livePost(30);
        $make = fn (StudioPostTarget $t, int $ago) => StudioProfileShare::create(['usersId' => $this->admin()->id, 'postId' => $t->postId, 'targetId' => $t->id,
            'brandId' => $this->brand()->id, 'postUrl' => $t->externalUrl, 'caption' => 'Panoorin niyo ito!', 'status' => 'ready',
            'dueAt' => now('Asia/Manila')->subMinutes($ago), 'delete_status' => 'active']);
        $reel = $make($reelPost, 5);
        $photo = $make($photoPost, 2);

        $this->assertTrue(StudioProfileShares::isReelUrl('https://www.facebook.com/reel/1171748685317682'));
        $this->assertTrue(StudioProfileShares::isReelUrl('https://www.facebook.com/aneeio/videos/1171748685317682/'));
        $this->assertFalse(StudioProfileShares::isReelUrl('https://www.facebook.com/111_222333'));

        // 1.5.0: the photo post goes; the reel waits, and says why
        $task = $as('1.5.0')->postJson('/api/studio-share/v1/next')->assertOk()->json('data.task');
        $this->assertSame($photo->id, $task['id']);
        $as('1.5.0')->postJson('/api/studio-share/v1/report', ['taskId' => $photo->id, 'ok' => true])->assertOk();
        $wait = $as('1.5.0')->postJson('/api/studio-share/v1/next')->assertOk();
        $this->assertNull($wait->json('data.task'));
        $this->assertSame(StudioProfileShares::reelUpdateMessage(), $wait->json('data.message'));
        $this->assertSame(['ready', 0], [$reel->fresh()->status, (int) $reel->fresh()->attempts], 'not tried, not used up');

        // "Share now" does not hand it to the old extension either
        $this->actingAs($this->admin())->postJson(route('studio-share.action'), ['id' => $reel->id, 'action' => 'now'])->assertOk();
        $this->assertNull($as('1.5.0')->postJson('/api/studio-share/v1/next')->json('data.task'));

        // 1.5.1 shares it
        $task = $as('1.5.1')->postJson('/api/studio-share/v1/next')->assertOk()->json('data.task');
        $this->assertSame([$reel->id, 'https://www.facebook.com/reel/1171748685317682'], [$task['id'], $task['url']]);
    }

    public function test_failures_before_post_are_tried_again_but_never_after_post_was_pressed(): void
    {
        $this->paired(['reviewFirst' => false, 'dailyMax' => 5]);
        $this->claude('Words one.', 'Words two.', 'Words three.');
        $this->livePost(10);
        $this->livePost(9);
        $this->livePost(8);
        StudioProfileShares::run();
        [$a, $b, $c] = StudioProfileShare::orderBy('id')->get()->all();
        foreach ([$a, $b, $c] as $i => $share) {
            $share->update(['dueAt' => now('Asia/Manila')->subMinutes(3 - $i)]);
        }

        // the Share button did not show: nothing was posted, so later again
        $this->api('POST', '/next');
        $this->api('POST', '/report', ['taskId' => $a->id, 'ok' => false, 'error' => ['code' => 'no_share_button', 'message' => 'The post\'s Share button was not found.']]);
        $a->refresh();
        $this->assertSame('ready', $a->status);
        $this->assertTrue($a->dueAt->gt(now('Asia/Manila')->addMinutes(29)));
        $this->assertStringContainsString('Trying again later', $a->lastError);

        // Post was pressed and then nothing clear: never again on its own
        $this->api('POST', '/next');
        $this->api('POST', '/report', ['taskId' => $b->id, 'ok' => false, 'error' => ['code' => 'unsure', 'message' => 'Post was pressed but the box is still open.']]);
        $this->assertSame('unsure', $b->fresh()->status);

        // started and never reported: unsure after 15 minutes
        $this->api('POST', '/next')->assertJsonPath('data.task.id', $c->id);
        $this->travel(16)->minutes();
        $this->api('POST', '/next');
        $this->assertSame('unsure', $c->fresh()->status);
        $this->assertSame(2, StudioProfileShare::where('status', 'unsure')->count());

        // the admin says it went out after all
        $this->actingAs($this->admin())->postJson(route('studio-share.action'), ['id' => $b->id, 'action' => 'done'])->assertOk();
        $this->assertSame('shared', $b->fresh()->status);
    }

    public function test_a_test_run_comes_first_and_posts_nothing_and_a_bad_key_is_refused(): void
    {
        $this->paired();
        $this->withHeaders(['Authorization' => 'Bearer fbs_wrong'])->postJson('/api/studio-share/v1/next')->assertStatus(401)->assertJsonPath('error.code', 'unauthorized');
        $this->actingAs($this->admin())->postJson(route('studio-share.test'), [])->assertStatus(422)->assertJsonFragment(['success' => false]);
        $this->actingAs($this->admin())->postJson(route('studio-share.test'), ['url' => 'https://www.facebook.com/aneeio/posts/123'])->assertOk();

        $task = $this->api('POST', '/next')->json('data.task');
        $this->assertSame(['test', true, 'https://www.facebook.com/aneeio/posts/123'], [$task['id'], $task['dryRun'], $task['url']]);
        $this->api('POST', '/report', ['taskId' => 'test', 'ok' => true, 'result' => ['steps' => ['Found the Share button', 'Typed the words', 'Test run: stopped before pressing it']]])->assertOk();
        $this->actingAs($this->admin())->getJson(route('studio-share.status'))->assertOk()
            ->assertJsonPath('data.test.ok', true)->assertJsonPath('data.testWaiting', false)->assertJsonPath('data.test.steps.1', 'Typed the words');
        $this->assertSame(0, StudioProfileShare::count());
        $this->assertSame([], $task['owner']); // any post: the extension goes by the tab's title

        // on the latest Page post (the address left empty): whose post it is goes along
        $fb = $this->livePost(30);
        $this->actingAs($this->admin())->postJson(route('studio-share.test'), [])->assertOk();
        $this->assertSame([$fb->account->name, $this->brand()->name], $this->api('POST', '/next')->json('data.task.owner'));
    }

    public function test_the_settings_page_saves_makes_a_key_and_hands_out_the_extension(): void
    {
        $this->actingAs($this->admin())->get(route('studio-settings.index'))->assertOk()
            ->assertSee('Share to my Facebook profile')->assertSee('Make extension key')->assertSee('Read views and reach');

        $save = fn (array $over = []) => $this->actingAs($this->admin())->postJson(route('studio-share.save'), array_merge([
            'enabled' => 1, 'reviewFirst' => 1, 'allBrands' => 0, 'brandIds' => [$this->brand()->id], 'delayMin' => 15, 'delayMax' => 60,
            'dayStart' => '09:00', 'dayEnd' => '20:00', 'dailyMax' => 2, 'voice' => 'Friendly, short.',
        ], $over));
        $save()->assertOk();
        $s = StudioShareSetting::sole();
        $this->assertSame([[$this->brand()->id], 15, 60, '09:00', '20:00', 2], [$s->brandIds, $s->delayMin, $s->delayMax, $s->dayStart, $s->dayEnd, $s->dailyMax]);
        $save(['delayMax' => 10])->assertStatus(422);
        $save(['dayEnd' => '08:00'])->assertStatus(422);

        $key = $this->actingAs($this->admin())->postJson(route('studio-share.token'))->assertOk()->json('data.token');
        $this->assertMatchesRegularExpression('/^fbs_[A-Za-z0-9]{40}$/', $key);
        $this->assertSame($s->id, StudioShareSetting::findByAgentToken($key)->id);
        $this->assertNull(StudioShareSetting::findByAgentToken('lia_' . substr($key, 4)), 'a LinkedIn-style key is not this one');

        $res = $this->actingAs($this->admin())->get(route('studio-share.download'))->assertOk();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($res->baseResponse->getFile()->getPathname()));
        $this->assertStringContainsString('"name": "DS AXIS Facebook Sharer"', $zip->getFromName('ds-axis-facebook-sharer/manifest.json'));
        $this->assertStringContainsString('"serverUrl":"http://localhost"', $zip->getFromName('ds-axis-facebook-sharer/config.js'));
        $this->assertNotFalse($zip->getFromName('ds-axis-facebook-sharer/facebook.js'));
        $zip->close();
    }

    public function test_the_ai_words_are_rewritten_on_request_and_a_failing_ai_hands_over_to_the_admin(): void
    {
        $this->paired();
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        $busy = ['error' => ['message' => 'overloaded']];
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($busy, 529)->push($busy, 529)->push($busy, 529)
            ->push(['content' => [['type' => 'text', 'text' => 'Fresh words from the AI.']], 'stop_reason' => 'end_turn'])]);
        $this->livePost(5);
        StudioProfileShares::run();
        StudioProfileShares::writeCaptions();
        StudioProfileShares::writeCaptions();
        $share = StudioProfileShare::sole();
        $this->assertSame('review', $share->status, 'after three tries it waits for the admin');
        $this->assertStringContainsString('Write them here, then approve', $share->lastError);
        $this->actingAs($this->admin())->postJson(route('studio-share.action'), ['id' => $share->id, 'action' => 'approve', 'caption' => ''])->assertStatus(422);

        $this->actingAs($this->admin())->postJson(route('studio-share.action'), ['id' => $share->id, 'action' => 'rewrite'])->assertOk()
            ->assertJsonPath('data.caption', 'Fresh words from the AI.')->assertJsonPath('data.status', 'review');
    }
}
