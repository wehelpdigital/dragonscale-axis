<?php

namespace Tests\Feature\Studio;

use App\Models\FbmFlow;
use App\Models\FbmListing;
use App\Models\FbmMessage;
use App\Models\FbmSetting;
use App\Models\FbmThread;
use App\Models\StudioSetting;
use App\Models\StudioShareSetting;
use App\Services\FbMarketplace\FbMarketplace;
use App\Services\FbMarketplace\FbmEngine;
use App\Services\FbMarketplace\FbmGraph;
use App\Services\FbMarketplace\FbmTemplates;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Facebook > Marketplace manager (2026-12-23): the Sharer extension (1.12.0, marketplace.js)
 * reads the Marketplace inbox and chats, sends the replies the reply flows write and puts up
 * new listings; DS AXIS keeps the chats, runs the flows (AI replies and decisions) and hands a
 * chat to the admin when it should.
 */
class FbMarketplaceTest extends StudioTestCase
{
    private string $key = '';

    private string $version = '1.12.0';

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_12_23_820000_create_fb_marketplace_tables.php'))->up();
        FbMarketplace::forget();
    }

    protected function tearDown(): void
    {
        FbMarketplace::forget();
        parent::tearDown();
    }

    // ------------------------------------------------------------------

    private function uid(): int
    {
        return (int) $this->admin()->id;
    }

    private function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    private function paired(): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->uid());
        $s->update(['dayStart' => '08:00', 'dayEnd' => '21:00', 'groupsLink' => false]);
        $this->travel(-1)->days();
        $this->key = $s->issueAgentToken();
        $this->travelBack();
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));

        return $s->fresh();
    }

    private function api(string $method, string $path, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => $this->version])->json($method, '/api/studio-share/v1' . $path, $body);
    }

    private function next(): array
    {
        return $this->api('POST', '/next')->assertOk()->json('data');
    }

    private function report(string $id, bool $ok, array $result = [], array $error = [])
    {
        return $this->api('POST', '/report', array_filter(['taskId' => $id, 'ok' => $ok, 'result' => $result, 'error' => $error], fn ($v) => $v !== []));
    }

    /** The next step, a few minutes later (the extension breathes a minute after each step). */
    private function nextLater(int $minutes = 2): array
    {
        $this->travel($minutes)->minutes();

        return $this->next();
    }

    private function on(array $values = []): void
    {
        FbMarketplace::saveSettings($this->uid(), array_merge(['enabled' => true, 'replyMin' => 0, 'replyMax' => 0, 'about' => 'Meet-ups at SM Fairview, GCash or cash.'], $values));
    }

    private function claude(): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
    }

    private function answer(array $json): array
    {
        return ['content' => [['type' => 'text', 'text' => json_encode($json)]], 'stop_reason' => 'end_turn'];
    }

    private function flow(string $template = 'answer', array $over = []): FbmFlow
    {
        return FbmFlow::create(array_merge(['usersId' => $this->uid(), 'name' => FbmTemplates::all()[$template]['name'],
            'graph' => json_encode(FbmTemplates::all()[$template]['graph']), 'isOn' => true, 'isDefault' => true, 'delete_status' => 'active'], $over));
    }

    /** A flow of written steps: one message, wait for a reply, then hand over. */
    private function simpleFlow(): FbmFlow
    {
        $graph = ['version' => 1, 'steps' => [
            ['id' => 's', 'kind' => 'start', 'data' => ['scope' => 'all', 'listingIds' => [], 'others' => true]],
            ['id' => 'a', 'kind' => 'send', 'data' => ['text' => 'Hi {buyer_first_name|there}! Available pa po ito.']],
            ['id' => 'w', 'kind' => 'wait_reply', 'data' => ['amount' => 1, 'unit' => 'days'], 'branches' => [
                ['key' => 'replied', 'label' => 'Replied', 'steps' => [['id' => 'h', 'kind' => 'handoff', 'data' => ['reason' => 'They answered.']]]],
                ['key' => 'no_reply', 'label' => 'No reply', 'steps' => [['id' => 'e', 'kind' => 'end', 'data' => ['outcome' => 'No answer']]]],
            ]],
        ]];

        return FbmFlow::create(['usersId' => $this->uid(), 'name' => 'Simple', 'graph' => json_encode($graph), 'isOn' => true, 'isDefault' => true, 'delete_status' => 'active']);
    }

    private function thread(array $over = []): FbmThread
    {
        static $n = 0;
        $n++;

        return FbmThread::create(array_merge(['usersId' => $this->uid(), 'threadKey' => 'k' . $n, 'threadUrl' => 'https://www.facebook.com/messages/t/' . (9000 + $n) . '/',
            'buyerName' => 'Maria Santos', 'listingTitle' => 'Rice thresher', 'status' => 'open', 'delete_status' => 'active'], $over));
    }

    private function listing(array $over = []): FbmListing
    {
        return FbmListing::create(array_merge(['usersId' => $this->uid(), 'title' => 'Rice thresher', 'price' => 15000, 'category' => 'Tools',
            'condition' => 'used_good', 'description' => 'Works well.', 'status' => 'draft', 'delete_status' => 'active'], $over));
    }

    // ------------------------------------------------------------------

    public function test_the_ready_made_flows_are_valid_and_the_graph_knows_its_steps(): void
    {
        foreach (FbmTemplates::all() as $key => $t) {
            $g = FbmGraph::from($t['graph'])->validate();
            $this->assertTrue($g->isValid(), $key . ': ' . ($g->firstError() ?? ''));
        }
        $this->assertTrue(FbmGraph::from(FbmTemplates::all()['answer']['graph'])->usesAi());
        $this->assertFalse(FbmGraph::from($this->simpleFlow()->graph)->usesAi());
        // a flow for chosen listings only takes those
        $graph = FbmTemplates::all()['available']['graph'];
        $graph['steps'][0]['data'] = ['scope' => 'listings', 'listingIds' => [7], 'others' => false];
        $this->assertTrue(FbmGraph::from($graph)->takes(7));
        $this->assertFalse(FbmGraph::from($graph)->takes(8));
        // an empty message, or a decision without choices, is refused; a long one is cut to what Facebook takes
        $bad = ['version' => 1, 'steps' => [['id' => 's', 'kind' => 'start', 'data' => []], ['id' => 'a', 'kind' => 'send', 'data' => ['text' => ' ']]]];
        $this->assertFalse(FbmGraph::from($bad)->validate()->isValid());
        $bad['steps'][1] = ['id' => 'a', 'kind' => 'decide', 'data' => ['branches' => []]];
        $this->assertFalse(FbmGraph::from($bad)->validate()->isValid());
        $long = ['version' => 1, 'steps' => [['id' => 's', 'kind' => 'start', 'data' => []], ['id' => 'a', 'kind' => 'send', 'data' => ['text' => str_repeat('x', 1200)]]]];
        $this->assertSame(FbmGraph::MAX_MESSAGE, mb_strlen(FbmGraph::from($long)->node('a')['data']['text']));
        // the same words as Facebook shows them
        $this->assertTrue(FbMarketplace::sameWords('Available pa po! 😊', 'available pa po'));
        $this->assertTrue(FbMarketplace::sameWords(str_repeat('Hello buyer, ', 8) . 'https://x.test/a', str_repeat('Hello buyer, ', 8) . 'x.test'));
        $this->assertFalse(FbMarketplace::sameWords('Yes', 'No'));
        $this->assertFalse(FbMarketplace::sameWords('', ''));
    }

    public function test_an_old_extension_is_told_to_download_again_and_nothing_goes_while_it_is_off(): void
    {
        $s = $this->paired();
        $this->assertFalse(FbMarketplace::hasWork($s));
        $this->assertNull(FbMarketplace::nextTask($s, $this->now())['task']);
        $this->on();
        $this->version = '1.11.1';
        $this->assertNull($this->next()['task']);
        $r = FbMarketplace::nextTask($s->fresh(), $this->now());
        $this->assertNull($r['task']);
        $this->assertStringContainsString('1.12.0', $r['message']);
        $this->assertTrue($this->api('GET', '/ping')->json('data.marketplaceEnabled'));
    }

    public function test_the_inbox_is_read_then_new_chats_then_a_flow_answers_and_the_reply_is_sent(): void
    {
        $this->paired();
        $this->on();
        $this->simpleFlow();
        $l = $this->listing(['status' => 'listed']);

        // 1. the inbox
        $t1 = $this->next()['task'];
        $this->assertSame(['mi-' . $this->uid(), 'mp_inbox', FbMarketplace::INBOX_URL], [$t1['id'], $t1['type'], $t1['url']]);
        // a step that is going holds the others
        $this->assertNull($this->nextLater()['task']);
        $this->report($t1['id'], true, ['threads' => [
            ['key' => '111', 'url' => 'https://www.facebook.com/messages/t/111/', 'name' => 'Maria Santos', 'title' => 'Rice thresher', 'snippet' => 'Available pa?', 'unread' => true, 'role' => 'selling'],
            ['key' => '222', 'url' => 'https://www.facebook.com/messages/t/222/', 'name' => 'Old Buyer', 'title' => 'Bike', 'snippet' => 'Thanks', 'unread' => false, 'role' => 'selling'],
            ['key' => 'bad', 'url' => 'https://evil.test/t/1', 'name' => 'X'],
        ]])->assertOk();
        $this->assertSame(2, FbmThread::count());
        $maria = FbmThread::where('threadKey', '111')->first();
        $this->assertTrue((bool) $maria->needsRead);
        $this->assertSame($l->id, (int) $maria->listingId);
        // an old chat from before it was switched on is kept, never answered
        $this->assertFalse((bool) FbmThread::where('threadKey', '222')->first()->needsRead);

        // 2. the new chat is read; the buyer wrote, so the flow starts and writes its message
        $t2 = $this->nextLater()['task'];
        $this->assertSame(['mt-' . $maria->id, 'mp_thread'], [$t2['id'], $t2['type']]);
        $this->report($t2['id'], true, ['name' => 'Maria Santos', 'title' => 'Rice thresher', 'messages' => [
            ['from' => 'them', 'text' => 'Hi, is this still available?'],
        ]])->assertOk();
        $maria->refresh();
        // (its message waits to go; the flow waits at "Wait for a reply" meanwhile)
        $this->assertSame(['waiting', 'w'], [$maria->runStatus, $maria->stepId]);
        $out = FbmMessage::where('direction', 'out')->first();
        $this->assertSame(['queued', 'flow', 'Hi Maria! Available pa po ito.'], [$out->status, $out->author, $out->body]);

        // 3. the reply goes, with what the buyer last wrote so the tab can see whether they wrote again
        $t3 = $this->nextLater()['task'];
        $this->assertSame(['ms-' . $out->id, 'mp_send', 'Hi Maria! Available pa po ito.', 'Hi, is this still available?', false],
            [$t3['id'], $t3['type'], $t3['text'], $t3['lastIn'], $t3['force']]);
        $this->report($t3['id'], true, ['state' => 'sent', 'messages' => [
            ['from' => 'them', 'text' => 'Hi, is this still available?'],
            ['from' => 'me', 'text' => 'Hi Maria! Available pa po ito.'],
        ]])->assertOk();
        $this->assertSame('sent', $out->fresh()->status);
        $this->assertSame(2, FbmMessage::count()); // what the tab read back is not kept twice
        (new FbmEngine())->run($this->now());
        $this->assertSame('waiting', $maria->fresh()->runStatus);

        // 4. the buyer answers (the inbox shows it), the chat is read, the flow hands it over
        $this->travel(15)->minutes();
        $t4 = $this->next()['task'];
        $this->assertSame('mp_inbox', $t4['type']);
        $this->report($t4['id'], true, ['threads' => [['key' => '111', 'url' => 'https://www.facebook.com/messages/t/111/', 'name' => 'Maria Santos', 'title' => 'Rice thresher', 'snippet' => 'Pwede po bukas?', 'unread' => true]]]);
        $t5 = $this->nextLater()['task'];
        $this->assertSame('mp_thread', $t5['type']);
        $this->report($t5['id'], true, ['messages' => [
            ['from' => 'them', 'text' => 'Hi, is this still available?'],
            ['from' => 'me', 'text' => 'Hi Maria! Available pa po ito.'],
            ['from' => 'them', 'text' => 'Pwede po bukas?'],
        ]]);
        $maria->refresh();
        $this->assertSame(['needs_you', 'done', 'They answered.'], [$maria->status, $maria->runStatus, $maria->handoffReason]);
        $this->assertSame(1, FbMarketplace::needsYouCount($this->uid()));
    }

    public function test_a_buyer_who_writes_again_first_gets_the_answer_written_again(): void
    {
        $this->paired();
        $this->on(['replyMin' => 5, 'replyMax' => 5]);
        $this->simpleFlow();
        $t = $this->thread(['needsRead' => true]);
        FbMarketplace::ingest($this->uid(), $t, [['from' => 'them', 'text' => 'Available pa?']], $this->now());
        $first = FbmMessage::where('direction', 'out')->first();
        $this->assertSame('queued', $first->status);

        // before it goes the buyer writes again: the queued answer is cancelled and the step writes it again
        FbMarketplace::ingest($this->uid(), $t->fresh(), [['from' => 'them', 'text' => 'Available pa?'], ['from' => 'them', 'text' => 'Magkano last price?']], $this->now());
        $this->assertSame('cancelled', $first->fresh()->status);
        $again = FbmMessage::where('direction', 'out')->where('status', 'queued')->get();
        $this->assertCount(1, $again);
        $this->assertNotSame($first->id, $again[0]->id);

        // the tab sees a newer message than the one answered: nothing typed ("stale"), the chat taken from what it read
        $this->travel(6)->minutes();
        $task = $this->next()['task'];
        $this->assertSame('ms-' . $again[0]->id, $task['id']);
        $this->assertSame('Magkano last price?', $task['lastIn']);
        $this->report($task['id'], true, ['state' => 'stale', 'messages' => [
            ['from' => 'them', 'text' => 'Available pa?'], ['from' => 'them', 'text' => 'Magkano last price?'], ['from' => 'them', 'text' => 'Hello?'],
        ]])->assertOk();
        $this->assertSame(['cancelled', FbMarketplace::STALE], [$again[0]->fresh()->status, $again[0]->fresh()->error]);
        $this->assertSame(3, FbmMessage::where('direction', 'in')->count());
        $this->assertSame(1, FbmMessage::where('direction', 'out')->where('status', 'queued')->count());

        // a chat whose reads keep disagreeing: after two "stale" in 2 hours the answer goes without that check
        $m = FbmMessage::where('direction', 'out')->where('status', 'queued')->first();
        FbmMessage::where('threadId', $t->id)->where('status', 'cancelled')->update(['error' => FbMarketplace::STALE]);
        $this->travel(6)->minutes();
        $task = $this->next()['task'];
        $this->assertSame('ms-' . $m->id, $task['id']);
        $this->assertTrue($task['force']);
    }

    public function test_an_answer_on_facebook_itself_stops_the_flow_and_ours_shown_differently_still_count_as_ours(): void
    {
        $this->paired();
        $this->on(['replyMin' => 5, 'replyMax' => 5]);
        $this->simpleFlow();
        $t = $this->thread();
        FbMarketplace::ingest($this->uid(), $t, [['from' => 'them', 'text' => 'Available pa?']], $this->now());
        $ours = FbmMessage::where('direction', 'out')->first();
        $ours->forceFill(['status' => 'unsure'])->save();

        // Facebook shows our message with an emoji dropped and its end cut: it is ours (now sent), not the admin answering
        $long = $ours->body;
        FbMarketplace::ingest($this->uid(), $t->fresh(), [['from' => 'them', 'text' => 'Available pa?'], ['from' => 'me', 'text' => rtrim($long, '.') . ' 🙂']], $this->now());
        $this->assertSame('sent', $ours->fresh()->status);
        $this->assertSame(FbMarketplace::fingerprint('out', rtrim($long, '.') . ' 🙂'), $ours->fresh()->fingerprint);
        $this->assertNotSame('stopped', $t->fresh()->runStatus);

        // words of ours that DS AXIS never wrote: someone answered on Facebook, the flow leaves the chat
        FbMarketplace::ingest($this->uid(), $t->fresh(), [['from' => 'them', 'text' => 'Available pa?'], ['from' => 'me', 'text' => rtrim($long, '.') . ' 🙂'],
            ['from' => 'me', 'text' => 'Sige po, kita tayo bukas 3pm.']], $this->now());
        $t->refresh();
        $this->assertSame(['stopped', 'You answered on Facebook'], [$t->runStatus, $t->outcome]);
        $this->assertSame('facebook', FbmMessage::where('body', 'Sige po, kita tayo bukas 3pm.')->value('author'));
    }

    public function test_the_ai_answers_decides_and_hands_over_what_it_cannot_answer(): void
    {
        $this->paired();
        $this->on();
        $this->claude();
        $this->flow('answer');
        $l = $this->listing(['status' => 'listed', 'aiNotes' => 'Lowest 14,000.']);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->answer(['text' => 'Yes po, available pa. Kailan niyo po gusto tingnan?', 'unsure' => false, 'why' => '']))
            ->push($this->answer(['choice' => 'haggle', 'why' => 'asks for a lower price']))
            ->push($this->answer(['text' => 'Pasensya na po, i-check ko muna.', 'unsure' => true, 'why' => 'price below the notes']))]);
        $t = $this->thread(['listingId' => $l->id]);
        FbMarketplace::ingest($this->uid(), $t, [['from' => 'them', 'text' => 'Available pa po?']], $this->now());
        $reply = FbmMessage::where('direction', 'out')->first();
        $this->assertSame('Yes po, available pa. Kailan niyo po gusto tingnan?', $reply->body);
        $sent = Http::recorded()[0][0]->data();
        $this->assertStringContainsString('Lowest 14,000.', json_encode($sent));
        $this->assertStringContainsString('SM Fairview', json_encode($sent));

        // it goes, the buyer haggles: the AI sorts it, writes an answer it is unsure of, and the chat is handed over with a holding reply to approve
        $reply->forceFill(['status' => 'sent', 'sentAt' => $this->now()])->save();
        (new FbmEngine())->run($this->now());
        FbMarketplace::ingest($this->uid(), $t->fresh(), [['from' => 'them', 'text' => 'Available pa po?'], ['from' => 'me', 'text' => $reply->body], ['from' => 'them', 'text' => '10k na lang po?']], $this->now());
        $t->refresh();
        $this->assertSame('needs_you', $t->status);
        $this->assertSame('review', FbmMessage::where('direction', 'out')->orderByDesc('id')->value('status'));
        $this->assertStringContainsString('Haggling', json_encode($t->trail));

        // the admin approves it (edited): it goes next
        $hold = FbmMessage::where('direction', 'out')->orderByDesc('id')->first();
        $this->actingAs($this->admin())->postJson(route('fb-marketplace.thread-action'), ['id' => $t->id, 'action' => 'approve', 'messageId' => $hold->id, 'text' => 'Sige po, 14,000 po ang lowest.'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertSame(['queued', 'Sige po, 14,000 po ang lowest.'], [$hold->fresh()->status, $hold->fresh()->body]);
        $this->travel(2)->minutes();
        $task = $this->next()['task'];
        $this->assertSame(['ms-' . $hold->id, 'Sige po, 14,000 po ang lowest.'], [$task['id'], $task['text']]);
    }

    public function test_a_listing_is_put_up_with_its_photos_reviewed_or_failed_and_a_limit_rests_it(): void
    {
        $this->paired();
        $admin = $this->admin();
        // the admin adds an item with photos and lists it
        $res = $this->actingAs($admin)->post(route('fb-marketplace.listing-save'), [
            'title' => 'Hand tractor', 'price' => '45000', 'category' => 'Tools', 'condition' => 'used_good', 'description' => 'Kubota, 2019.', 'queue' => 1,
            'photos' => [UploadedFile::fake()->image('a.jpg', 800, 600), UploadedFile::fake()->image('b.jpg', 800, 600)],
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertTrue($res->json('success'));
        $l = FbmListing::first();
        $this->assertSame('queued', $l->status);
        $this->assertCount(2, $l->photos);

        $task = $this->next()['task'];
        $this->assertSame(['ml-' . $l->id, 'mp_list', 'Hand tractor', '45000', 'Tools', 'Used - good', true], [$task['id'], $task['type'], $task['title'], $task['price'], $task['category'], $task['condition'], $task['publish']]);
        $this->assertCount(2, $task['media']);
        // its photos are open to the signed link only
        $this->get($task['media'][0]['mediaUrl'])->assertOk();
        $this->get(route('fb-marketplace.photo', ['l' => $l->id, 'i' => 0]))->assertStatus(403);

        $this->report($task['id'], true, ['state' => 'listed', 'listingUrl' => 'https://www.facebook.com/marketplace/item/123456789/'])->assertOk();
        $l->refresh();
        $this->assertSame(['listed', '123456789'], [$l->status, $l->fbListingId]);

        // "review": the form is left filled in for the admin
        $two = $this->listing(['title' => 'Water pump', 'photos' => $l->photos, 'status' => 'queued', 'queuedAt' => $this->now()]);
        FbMarketplace::saveSettings($this->uid(), ['publish' => 'review', 'listingGap' => 5]);
        $task = $this->nextLater(10)['task'];
        $this->assertSame(['ml-' . $two->id, false], [$task['id'], $task['publish']]);
        $this->report($task['id'], true, ['state' => 'review']);
        $this->assertSame('needs_you', $two->fresh()->status);

        // a limit message: nothing more for 12 hours
        $three = $this->listing(['title' => 'Sprayer', 'photos' => $l->photos, 'status' => 'queued', 'queuedAt' => $this->now()]);
        $task = $this->nextLater(10)['task'];
        $this->assertSame('ml-' . $three->id, $task['id']);
        $this->report($task['id'], false, [], ['code' => 'fb_limit', 'message' => "You can't use this feature right now"]);
        $this->assertSame('queued', $three->fresh()->status);
        $this->assertTrue(FbmSetting::where('usersId', $this->uid())->first()->pausedUntil->gt($this->now()->addHours(11)));
        $this->assertNull($this->nextLater(10)['task']);
        $this->actingAs($admin)->postJson(route('fb-marketplace.switch'), ['on' => 1, 'resume' => 1])->assertOk();
        $this->assertNull(FbmSetting::where('usersId', $this->uid())->first()->pausedUntil);

        // a listing without a photo is not queued
        $four = $this->listing(['title' => 'No photo']);
        $this->actingAs($admin)->postJson(route('fb-marketplace.listing-action'), ['id' => $four->id, 'action' => 'queue'])->assertStatus(422);
    }

    public function test_a_step_that_never_reports_is_given_back_and_the_other_extension_steps_wait_for_marketplace(): void
    {
        $s = $this->paired();
        $this->on();
        $this->simpleFlow();
        $t = $this->thread();
        FbMarketplace::ingest($this->uid(), $t, [['from' => 'them', 'text' => 'Available pa?']], $this->now());
        $m = FbmMessage::where('direction', 'out')->first();
        $task = $this->next()['task'];
        // the inbox first when it is due? a reply that is due goes before it
        $this->assertSame('ms-' . $m->id, $task['id']);
        $this->travel(13)->minutes();
        FbMarketplace::expireStale($this->uid(), $this->now());
        $this->assertSame('unsure', $m->fresh()->status);
        $this->assertTrue((bool) $t->fresh()->needsRead);
        // a report for a step DS AXIS no longer has, or another user's, is refused
        $this->report('ms-999999', true, ['state' => 'sent'])->assertStatus(404);
        $this->assertTrue(\App\Services\Studio\StudioGroupShares::validTaskId('ml-5'));
        $this->assertFalse(\App\Services\Studio\StudioGroupShares::validTaskId('mx-5'));
        // the command moves the flows
        $this->artisan('fb:marketplace')->assertExitCode(0);
    }

    public function test_the_pages_the_inbox_and_the_flows(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $flow = $this->flow('available');
        $t = $this->thread(['status' => 'needs_you', 'handoffReason' => 'They want to buy.']);
        FbmMessage::create(['usersId' => $this->uid(), 'threadId' => $t->id, 'direction' => 'in', 'body' => 'Kukunin ko na po', 'fingerprint' => FbMarketplace::fingerprint('in', 'Kukunin ko na po'),
            'status' => 'read', 'delete_status' => 'active']);
        $this->listing(['status' => 'listed']);

        foreach (['fb-marketplace.index' => 'How it works', 'fb-marketplace.listings' => 'Marketplace', 'fb-marketplace.inbox' => 'Answer now with a flow',
            'fb-marketplace.flows' => 'Start from a ready-made flow', 'fb-marketplace.settings' => 'About you, for the AI'] as $route => $text) {
            $this->actingAs($admin)->get(route($route))->assertOk()->assertSee($text);
        }
        $this->actingAs($admin)->get(route('fb-marketplace.flow', ['id' => $flow->id]))->assertOk();
        $this->actingAs($admin)->get(route('fb-marketplace.flow', ['id' => 999999]))->assertStatus(404);

        $data = $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->assertOk()->json('data');
        $this->assertTrue($data['status']['enabled']);
        $this->assertTrue($data['status']['extension']['connected']);
        $this->assertSame(1, $data['status']['numbers']['needsYou']);

        $inbox = $this->actingAs($admin)->getJson(route('fb-marketplace.inbox-data', ['show' => 'needs_you']))->assertOk()->json('data');
        $this->assertSame($t->id, $inbox['threads'][0]['id']);
        $one = $this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $t->id]))->assertOk()->json('data');
        $this->assertSame('Kukunin ko na po', $one['messages'][0]['text']);

        // the admin answers from DS AXIS: it goes as written (no "the buyer wrote again" check)
        $this->actingAs($admin)->postJson(route('fb-marketplace.thread-action'), ['id' => $t->id, 'action' => 'reply', 'text' => 'Sige po, salamat!'])->assertOk();
        $this->travel(2)->minutes();
        $task = $this->next()['task'];
        $this->assertSame(['mp_send', 'Sige po, salamat!', true], [$task['type'], $task['text'], $task['force']]);

        // flows: copy, default, switch, delete; a broken one is saved switched off, and cannot be switched on
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-create'), ['template' => 'handover'])->assertOk();
        $this->assertSame(2, FbmFlow::active()->count());
        $list = $this->actingAs($admin)->getJson(route('fb-marketplace.flows-data'))->assertOk()->json('data');
        $this->assertCount(2, $list['flows']);
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-save'), ['id' => $flow->id, 'name' => 'Broken',
            'graph' => json_encode(['version' => 1, 'steps' => [['id' => 's', 'kind' => 'start', 'data' => []], ['id' => 'x', 'kind' => 'decide', 'data' => ['branches' => []]]]])])
            ->assertOk()->assertJsonPath('data.flow.on', false);
        $this->assertFalse((bool) $flow->fresh()->isOn);
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-switch'), ['id' => $flow->id, 'on' => 1])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-copy'), ['id' => $flow->id])->assertOk();
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-delete'), ['id' => $flow->id])->assertOk();
        $this->assertSame('deleted', $flow->fresh()->delete_status);

        // another admin sees none of it
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->getJson(route('fb-marketplace.thread', ['id' => $t->id]))->assertStatus(404);
        $this->actingAs($other)->postJson(route('fb-marketplace.thread-action'), ['id' => $t->id, 'action' => 'close'])->assertStatus(404);

        // settings: the hours must make sense
        $this->actingAs($admin)->postJson(route('fb-marketplace.settings-save'), ['dayStart' => 20, 'dayEnd' => 8])->assertStatus(422);
    }
}
