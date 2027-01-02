<?php

namespace Tests\Feature\Studio;

use App\Models\FbmFlow;
use App\Models\FbmListing;
use App\Models\FbmLog;
use App\Models\FbmMessage;
use App\Models\FbmSetting;
use App\Models\FbmThread;
use App\Models\StudioSetting;
use App\Models\StudioShareSetting;
use App\Services\FbMarketplace\FbMarketplace;
use App\Services\FbMarketplace\FbmAi;
use App\Services\FbMarketplace\FbmChatLines;
use App\Services\FbMarketplace\FbmEngine;
use App\Services\FbMarketplace\FbmGraph;
use App\Services\FbMarketplace\FbmImport;
use App\Services\FbMarketplace\FbmScan;
use App\Services\FbMarketplace\FbmTemplates;
use App\Services\FbMarketplace\FbmUpkeep;
use App\Services\FbMarketplace\FbmWaiting;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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

    private string $version = '1.14.1';

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_12_23_820000_create_fb_marketplace_tables.php'))->up();
        (require base_path('database/migrations/2026_12_23_900000_fb_marketplace_import.php'))->up();
        (require base_path('database/migrations/2026_12_24_100000_fb_marketplace_chats_sorted.php'))->up();
        (require base_path('database/migrations/2026_12_24_300000_fb_marketplace_per_listing.php'))->up();
        (require base_path('database/migrations/2026_12_24_400000_fb_marketplace_reply_photos.php'))->up();
        (require base_path('database/migrations/2026_12_25_100000_fb_marketplace_archive.php'))->up();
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
        $this->importDone();
    }

    /** What was on Facebook already is in (the import's own tests start it). */
    private function importDone(): void
    {
        $row = FbMarketplace::row($this->uid());
        if ($row->importState === null) {
            $row->forceFill(['importState' => 'done', 'importDoneAt' => $this->now(), 'listingsReadAt' => $this->now()])->save();
        }
    }

    private function claude(): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
    }

    private function answer(array $json): array
    {
        return ['content' => [['type' => 'text', 'text' => json_encode($json)]], 'stop_reason' => 'end_turn'];
    }

    /** The listing the flows of these tests answer (a reply flow is one listing's own, 2026-12-24): "Rice thresher", listed. */
    private function sold(): FbmListing
    {
        return FbmListing::active()->forUser($this->uid())->where('title', 'Rice thresher')->where('status', 'listed')->orderBy('id')->first()
            ?? $this->listing(['status' => 'listed', 'listedAt' => $this->now()->subDays(3)]);
    }

    private function flow(string $template = 'answer', array $over = []): FbmFlow
    {
        return FbmFlow::create(array_merge(['usersId' => $this->uid(), 'name' => FbmTemplates::all()[$template]['name'],
            'graph' => json_encode(FbmTemplates::all()[$template]['graph']), 'isOn' => true, 'isDefault' => false, 'delete_status' => 'active',
            'listingId' => array_key_exists('listingId', $over) ? $over['listingId'] : $this->sold()->id], $over));
    }

    /** A flow of written steps: one message, wait for a reply, then hand over. */
    private function simpleFlow(): FbmFlow
    {
        $graph = ['version' => 1, 'steps' => [
            ['id' => 's', 'kind' => 'start', 'data' => []],
            ['id' => 'a', 'kind' => 'send', 'data' => ['text' => 'Hi {buyer_first_name|there}! Available pa po ito.']],
            ['id' => 'w', 'kind' => 'wait_reply', 'data' => ['amount' => 1, 'unit' => 'days'], 'branches' => [
                ['key' => 'replied', 'label' => 'Replied', 'steps' => [['id' => 'h', 'kind' => 'handoff', 'data' => ['reason' => 'They answered.']]]],
                ['key' => 'no_reply', 'label' => 'No reply', 'steps' => [['id' => 'e', 'kind' => 'end', 'data' => ['outcome' => 'No answer']]]],
            ]],
        ]];

        return FbmFlow::create(['usersId' => $this->uid(), 'name' => 'Simple', 'graph' => json_encode($graph), 'isOn' => true, 'isDefault' => false, 'delete_status' => 'active',
            'listingId' => $this->sold()->id]);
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
        // (2026-12-24) a flow is one listing's own: its start has nothing to pick, an old start's choices are dropped
        $old = ['version' => 1, 'steps' => [['id' => 's', 'kind' => 'start', 'data' => ['scope' => 'listings', 'listingIds' => [7], 'others' => false]]]];
        $this->assertSame([], FbmGraph::from($old)->node('s')['data']);
        // a flow shows a chat in the inbox (for a listing whose chats stay with the AI until then) at "Show in my inbox" or "Hand over to me"
        $this->assertTrue(FbmGraph::from($this->simpleFlow()->graph)->shows());
        $quiet = ['version' => 1, 'steps' => [['id' => 's', 'kind' => 'start', 'data' => []], ['id' => 'a', 'kind' => 'send', 'data' => ['text' => 'Hi']]]];
        $this->assertFalse(FbmGraph::from($quiet)->shows());
        $quiet['steps'][] = ['id' => 'i', 'kind' => 'inbox', 'data' => ['note' => 'Look at this one']];
        $this->assertTrue(FbmGraph::from($quiet)->shows());
        // "If...": a condition of the inventory, two ways (Yes / No); an unknown condition is "none left", the number kept in bounds
        $if = FbmGraph::from(['version' => 1, 'steps' => [['id' => 's', 'kind' => 'start', 'data' => []],
            ['id' => 'c', 'kind' => 'check', 'data' => ['cond' => 'left_atmost', 'n' => 999999], 'branches' => [
                ['key' => 'yes', 'steps' => [['id' => 'y', 'kind' => 'send', 'data' => ['text' => 'Last one!']]]],
                ['key' => 'no', 'steps' => [['id' => 'n', 'kind' => 'end', 'data' => []]]],
            ]]]])->validate();
        $this->assertTrue($if->isValid(), (string) $if->firstError());
        $this->assertSame(['left_atmost', 100000], [$if->node('c')['data']['cond'], $if->node('c')['data']['n']]);
        $this->assertSame('3 or fewer are left', FbmGraph::conditionText(['cond' => 'left_atmost', 'n' => 3]));
        $this->assertSame('none_left', FbmGraph::from(['version' => 1, 'steps' => [['id' => 's', 'kind' => 'start', 'data' => []], ['id' => 'c', 'kind' => 'check', 'data' => ['cond' => 'what']]]])->node('c')['data']['cond']);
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
        $this->assertStringContainsString('1.14.1', $r['message']);
        $this->assertTrue($this->api('GET', '/ping')->json('data.marketplaceEnabled'));
    }

    public function test_the_inbox_is_read_then_new_chats_then_a_flow_answers_and_the_reply_is_sent(): void
    {
        $this->paired();
        $this->on();
        $this->simpleFlow();
        $l = $this->sold();

        // 1. the inbox
        $t1 = $this->next()['task'];
        // (the inbox page, then Messenger's Marketplace chats when the page shows none with an address: 1.14.0)
        $this->assertSame(['mi-' . $this->uid(), 'mp_inbox', FbMarketplace::INBOX_URL, FbMarketplace::MESSENGER_URL], [$t1['id'], $t1['type'], $t1['url'], $t1['alsoUrl']]);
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
        // an old chat from before it was switched on is kept, read once quietly (1.14.1), never answered
        $old = FbmThread::where('threadKey', '222')->first();
        $this->assertSame([true, true, true], [(bool) $old->needsRead, (bool) $old->importRead, (bool) $old->context['before']]);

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
        // (the old chat, after the ones with something new: read quietly, nothing answered)
        $tq = $this->nextLater()['task'];
        $this->assertSame(['mt-' . $old->id, 'mp_thread'], [$tq['id'], $tq['type']]);
        $this->report($tq['id'], true, ['messages' => [['from' => 'me', 'text' => 'Salamat po'], ['from' => 'them', 'text' => 'Thanks']]])->assertOk();
        $old->refresh();
        $this->assertSame([null, true, false, 0], [$old->runStatus, (bool) $old->unanswered, (bool) $old->importRead, FbmMessage::where('threadId', $old->id)->whereIn('status', ['queued', 'review'])->count()]);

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
        $t = $this->thread(['needsRead' => true, 'listingId' => $this->sold()->id]);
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
        $t = $this->thread(['listingId' => $this->sold()->id]);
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
        $l = $this->listing(['status' => 'listed', 'aiNotes' => 'Lowest 14,000.']);
        $this->flow('answer', ['listingId' => $l->id]);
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
        $this->importDone();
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
        $t = $this->thread(['listingId' => $this->sold()->id]);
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
        $this->assertTrue(\App\Services\Studio\StudioGroupShares::validTaskId('mx-5'));
        $this->assertFalse(\App\Services\Studio\StudioGroupShares::validTaskId('mq-5'));
        // the command moves the flows
        $this->artisan('fb:marketplace')->assertExitCode(0);
    }

    /** A tiny real JPEG (what Facebook's photo servers send). */
    private function jpeg(): string
    {
        $im = imagecreatetruecolor(8, 6);
        ob_start();
        imagejpeg($im);

        return (string) ob_get_clean();
    }

    public function test_facebooks_words_are_read_as_dates_prices_statuses_conditions_and_categories(): void
    {
        $now = Carbon::parse('2026-11-25 10:00:00', 'Asia/Manila');
        $this->assertSame('2026-11-25 08:00', FbmImport::when('2h', $now)->format('Y-m-d H:i'));
        $this->assertSame('2026-11-22', FbmImport::when('3d', $now)->format('Y-m-d'));
        $this->assertSame('2026-11-11', FbmImport::when('2w', $now)->format('Y-m-d'));
        $this->assertSame('2026-11-24', FbmImport::when('Yesterday', $now)->format('Y-m-d'));
        // (a Wednesday: "Mon" is two days back, "Wed" a week back)
        $this->assertSame('2026-11-23', FbmImport::when('Mon', $now)->format('Y-m-d'));
        $this->assertSame('2026-11-18', FbmImport::when('Wed', $now)->format('Y-m-d'));
        $this->assertSame('2026-11-25 08:30', FbmImport::when('8:30 AM', $now)->format('Y-m-d H:i'));
        $this->assertSame('2026-11-24 21:15', FbmImport::when('9:15 PM', $now)->format('Y-m-d H:i'));
        $this->assertSame('2026-11-05', FbmImport::when('Nov 5', $now)->format('Y-m-d'));
        $this->assertSame('2025-12-05', FbmImport::when('Dec 5', $now)->format('Y-m-d'));
        $this->assertSame('2024-02-29', FbmImport::when('Feb 29, 2024', $now)->format('Y-m-d'));
        $this->assertNull(FbmImport::when('Active now', $now));
        $this->assertNull(FbmImport::when('', $now));

        $this->assertSame(15000.0, FbmImport::price('₱15,000'));
        $this->assertSame(1500.5, FbmImport::price('PHP 1,500.50'));
        $this->assertSame(15000.0, FbmImport::price('₱15K'));
        $this->assertSame(0.0, FbmImport::price('Free'));
        $this->assertNull(FbmImport::price('Price on request'));

        $this->assertSame('listed', FbmImport::statusFrom('Active'));
        $this->assertSame('listed', FbmImport::statusFrom('Pending'));
        $this->assertSame('listed', FbmImport::statusFrom('In stock'));
        $this->assertSame('sold', FbmImport::statusFrom('Sold'));
        $this->assertSame('sold', FbmImport::statusFrom('Out of stock'));
        $this->assertSame('draft', FbmImport::statusFrom('Draft'));
        $this->assertSame('removed', FbmImport::statusFrom("This listing doesn't follow our Commerce Policies"));

        $this->assertSame('used_like_new', FbmImport::condition('Used - Like New'));
        $this->assertSame('used_good', FbmImport::condition('Used - Good'));
        $this->assertSame('used_fair', FbmImport::condition('Used - Fair'));
        $this->assertSame('new', FbmImport::condition('New'));
        $this->assertNull(FbmImport::condition('Blue'));
        $this->assertSame('Electronics & computers', FbmImport::category('electronics and computers'));
        $this->assertSame('Tools', FbmImport::category('Tools'));
        $this->assertNull(FbmImport::category('Vehicles'));

        // only Facebook's own photo servers are ever downloaded
        $this->assertNotSame('', FbmImport::photoAddress('https://scontent.fmnl4-1.fna.fbcdn.net/v/t45/a.jpg?_nc=1'));
        $this->assertSame('', FbmImport::photoAddress('https://fbcdn.net.evil.test/a.jpg'));
        $this->assertSame('', FbmImport::photoAddress('http://scontent.xx.fbcdn.net/a.jpg'));
        $this->assertSame('', FbmImport::photoAddress('https://127.0.0.1/a.jpg'));
    }

    public function test_what_is_on_facebook_already_is_brought_in_and_nothing_from_before_is_answered(): void
    {
        $this->version = '1.14.1';
        $admin = $this->admin();
        $s = $this->paired();
        // a listing of ours whose Publish never said where it went
        $ours = $this->listing(['title' => 'Hand tractor', 'status' => 'needs_you', 'lastError' => 'Look at your listings.']);
        // nothing until the manager is opened; then it starts by itself (the manager itself is still off)
        $this->assertFalse(FbMarketplace::hasWork($s));
        $data = $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->assertOk()->json('data.status.import');
        $this->assertSame(['new', true, false], [$data['state'], $data['going'], $data['canAgent']]); // its version is known at its first call
        $this->assertFalse(FbMarketplace::settings($this->uid())['enabled']);

        // 1. "Your listings" (at 10 pm too: only reading, outside the hours)
        $this->travelTo(Carbon::parse('2026-11-25 22:30:00', 'Asia/Manila'));
        $t1 = $this->next()['task'];
        $this->assertSame(['mm-' . $this->uid(), 'mp_mine', FbmImport::MINE_URL], [$t1['id'], $t1['type'], $t1['url']]);
        $this->report($t1['id'], true, ['listings' => [
            ['id' => '111111', 'title' => 'Rice thresher', 'price' => '₱15,000', 'status' => 'Active', 'image' => 'https://scontent.fmnl4-1.fna.fbcdn.net/v/t45/cover.jpg?x=1'],
            ['id' => '222222', 'title' => 'Old bike', 'price' => '₱2,500', 'status' => 'Sold'],
            ['title' => 'Water pump', 'price' => 'Free', 'status' => 'Active', 'image' => 'https://evil.test/a.jpg'],
            ['id' => '444444', 'title' => 'Hand tractor', 'price' => '₱45,000', 'status' => 'Active'],
            ['id' => '111111', 'title' => 'Rice thresher', 'price' => '₱15,000', 'status' => 'Active'],
            ['id' => '1', 'title' => ''],
        ]])->assertOk();
        $rice = FbmListing::where('fbListingId', '111111')->first();
        $this->assertSame(['listed', 15000.0, 'Active', true], [$rice->status, (float) $rice->price, $rice->fbStatus, (bool) $rice->needsDetails]);
        $this->assertNotNull($rice->importedAt);
        $this->assertNull($rice->listedAt); // (an import never counts as today's listings)
        $this->assertSame('sold', FbmListing::where('fbListingId', '222222')->value('status'));
        $pump = FbmListing::where('title', 'Water pump')->first();
        $this->assertSame([0.0, null, false], [(float) $pump->price, $pump->photoUrls, (bool) $pump->needsDetails]);
        // ours is matched by its title and follows Facebook: listed, with its address
        $ours->refresh();
        $this->assertSame(['listed', '444444', null], [$ours->status, $ours->fbListingId, $ours->importedAt]);
        $this->assertSame(4, FbmListing::count());
        $this->assertSame('inbox', FbmSetting::where('usersId', $this->uid())->value('importState'));
        // (the rice thresher's own reply flow)
        $this->assertSame($rice->id, (int) $this->simpleFlow()->listingId);

        // 2. the whole inbox
        $t2 = $this->nextLater()['task'];
        $this->assertSame(['mx-' . $this->uid(), 'mp_inbox', true, 300], [$t2['id'], $t2['type'], $t2['import'], $t2['max']]);
        $this->report($t2['id'], true, ['threads' => [
            ['key' => '901', 'url' => 'https://www.facebook.com/messages/t/901/', 'name' => 'Maria Santos', 'title' => 'Rice thresher', 'snippet' => 'Last price po?', 'unread' => true, 'role' => 'selling', 'when' => '2h'],
            ['key' => '902', 'url' => 'https://www.facebook.com/messages/t/902/', 'name' => 'Juan Cruz', 'title' => 'Old bike', 'snippet' => 'You: Sige po', 'unread' => false, 'role' => 'selling', 'when' => 'Nov 5'],
        ]])->assertOk();
        $maria = FbmThread::where('threadKey', '901')->first();
        $this->assertSame([true, true, $rice->id], [(bool) $maria->importRead, (bool) $maria->needsRead, (int) $maria->listingId]);
        $this->assertSame('2026-11-25 20:32', $maria->lastMessageAt->copy()->timezone('Asia/Manila')->format('Y-m-d H:i')); // "2h" before 22:32
        $this->assertSame('chats', FbmSetting::where('usersId', $this->uid())->value('importState'));

        // 3. each chat, newest first, read quietly: kept, nothing answered
        $t3 = $this->nextLater()['task'];
        $this->assertSame(['mt-' . $maria->id, 'mp_thread'], [$t3['id'], $t3['type']]);
        $this->report($t3['id'], true, ['name' => 'Maria Santos', 'messages' => [
            ['from' => 'them', 'text' => 'Available pa po?'], ['from' => 'me', 'text' => 'Yes po'], ['from' => 'them', 'text' => 'Last price po?'],
        ]])->assertOk();
        $maria->refresh();
        $this->assertSame([null, true, false], [$maria->runStatus, (bool) $maria->unanswered, (bool) $maria->importRead]);
        $this->assertSame(0, FbmMessage::where('threadId', $maria->id)->whereIn('status', ['queued', 'review'])->count());
        $this->assertSame(3, FbmMessage::where('threadId', $maria->id)->where('imported', true)->whereNull('sentAt')->count());
        $juan = FbmThread::where('threadKey', '902')->first();
        $t4 = $this->nextLater()['task'];
        $this->assertSame('mt-' . $juan->id, $t4['id']);
        $this->report($t4['id'], true, ['messages' => [['from' => 'them', 'text' => 'Magkano?'], ['from' => 'me', 'text' => 'Sige po']]])->assertOk();
        $this->assertFalse((bool) $juan->fresh()->unanswered);
        $this->assertNull($juan->fresh()->runStatus);

        // 4. each new listing's page: its words, condition, category, place and photos
        $t5 = $this->nextLater()['task'];
        $this->assertSame(['md-' . $rice->id, 'mp_item', FbmImport::itemUrl('111111')], [$t5['id'], $t5['type'], $t5['url']]);
        $this->report($t5['id'], true, ['description' => 'Kubota thresher, 2022. Gumagana.', 'condition' => 'Used - Like New', 'category' => 'Tools', 'location' => 'Cabanatuan City',
            'photos' => ['https://scontent.xx.fbcdn.net/v/1.jpg', 'https://scontent.xx.fbcdn.net/v/2.jpg', 'https://evil.test/3.jpg']])->assertOk();
        $rice->refresh();
        $this->assertSame(['Kubota thresher, 2022. Gumagana.', 'used_like_new', 'Tools', 'Cabanatuan City', 2],
            [$rice->description, $rice->condition, $rice->category, $rice->location, count($rice->photoUrls)]);
        $t6 = $this->nextLater()['task'];
        $this->assertSame('md-' . FbmListing::where('fbListingId', '222222')->value('id'), $t6['id']);
        $this->report($t6['id'], false, [], ['code' => 'not_found', 'message' => 'Facebook says the listing is not there any more.'])->assertOk();
        $this->assertSame('sold', FbmListing::where('fbListingId', '222222')->value('status'));

        // 5. done: nothing more, and the manager's hours hold again
        $this->assertNull($this->nextLater()['task']);
        $row = FbmSetting::where('usersId', $this->uid())->first();
        $this->assertSame(['done', 4, 2, 1], [$row->importState, (int) $row->importCounts['listings'], (int) $row->importCounts['chats'], (int) $row->importCounts['unanswered']]);
        $this->assertFalse(FbMarketplace::hasWork($s->fresh()));

        // the photos come from Facebook's servers (never another address)
        Http::fake(['scontent.xx.fbcdn.net/*' => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']), '*' => Http::response('nope', 500)]);
        $this->artisan('fb:marketplace')->assertExitCode(0);
        $rice->refresh();
        $this->assertCount(2, $rice->photos);
        $this->assertNull($rice->photoUrls);
        $this->assertSame('image/jpeg', $rice->photos[0]['mime']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.test'));
        $this->actingAs($admin)->get(FbMarketplace::photoUrl($rice, 0))->assertOk();

        // the pages show them: the listing from Facebook, the chat not answered
        $list = $this->actingAs($admin)->getJson(route('fb-marketplace.listings-data', ['show' => 'imported']))->assertOk()->json('data');
        $this->assertCount(3, $list['listings']);
        $this->assertTrue($list['listings'][0]['imported']);
        $inbox = $this->actingAs($admin)->getJson(route('fb-marketplace.inbox-data', ['show' => 'unanswered']))->assertOk()->json('data');
        $this->assertSame([1, $maria->id], [$inbox['counts']['unanswered'], $inbox['threads'][0]['id']]);
        $one = $this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $maria->id]))->assertOk()->json('data');
        $this->assertSame([true, true, null], [$one['unanswered'], $one['messages'][0]['imported'], $one['messages'][0]['at']]);

        // "Let a flow answer them": into the flow, answered at the next minute
        $this->travelTo(Carbon::parse('2026-11-26 10:00:00', 'Asia/Manila'));
        $this->actingAs($admin)->postJson(route('fb-marketplace.threads-start'))->assertOk()->assertJsonPath('data.started', 1);
        $maria->refresh();
        $this->assertSame(['active', false], [$maria->runStatus, (bool) $maria->unanswered]);
        (new FbmEngine())->run($this->now());
        $this->assertSame('queued', FbmMessage::where('threadId', $maria->id)->where('author', 'flow')->value('status'));

        // "Check Facebook again" reads it all again; once done, a listing sold on Facebook is sold here
        $this->actingAs($admin)->postJson(route('fb-marketplace.import'))->assertOk();
        $this->assertSame('listings', FbmSetting::where('usersId', $this->uid())->value('importState'));
        FbmMessage::where('threadId', $maria->id)->where('author', 'flow')->update(['status' => 'cancelled']);
        $t7 = $this->nextLater()['task'];
        $this->assertSame('mp_mine', $t7['type']);
        $this->report($t7['id'], true, ['listings' => [['id' => '444444', 'title' => 'Hand tractor', 'price' => '₱45,000', 'status' => 'Sold']]])->assertOk();
        $this->assertSame('sold', $ours->fresh()->status);
        // (the rice thresher was not in this read: nothing is inferred from what a read did not reach)
        $this->assertSame('listed', $rice->fresh()->status);
    }

    public function test_only_your_own_listings_the_profile_only_gives_their_address_and_someone_elses_is_taken_out(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->assertOk();
        $this->travelTo(Carbon::parse('2026-11-25 10:00:00', 'Asia/Manila'));
        // an older extension is told to download the one that brings in your listings and chats (1.14.1)
        $this->version = '1.13.5';
        $this->assertNull($this->next()['task']);
        $this->assertFalse($this->actingAs($admin)->getJson(route('fb-marketplace.data'))->json('data.status.import.canAgent'));
        $this->version = '1.14.1';

        // 1. Your listings: a card without its address, so the profile is looked at next
        $t1 = $this->nextLater()['task'];
        $this->assertSame([FbmImport::MINE_URL, null], [$t1['url'], $t1['source'] ?? null]);
        $this->report($t1['id'], true, ['source' => 'selling', 'fbUserId' => '100012345678', 'listings' => [
            ['title' => 'Water pump', 'price' => '₱1,200', 'status' => 'Active'],
            ['id' => '555555', 'title' => 'Corn sheller', 'price' => '₱8,000', 'status' => 'Active'],
        ]])->assertOk();
        $pump = FbmListing::where('title', 'Water pump')->first();
        $this->assertSame([null, false], [$pump->fbListingId, (bool) $pump->needsDetails]);
        $row = FbmSetting::where('usersId', $this->uid())->first();
        $this->assertSame(['listings', '100012345678', true], [$row->importState, $row->values['fbUserId'], $row->values['mineProfile']]);
        $im = $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->json('data.status.import');
        $this->assertSame([true, 'Reading your listings on your Marketplace profile'], [$im['profilePass'], $im['stateText']]);

        // 2. the profile gives the pump its address; one that was not on Your listings is not brought in
        $t2 = $this->nextLater()['task'];
        $this->assertSame(['mm-' . $this->uid(), 'mp_mine', 'profile', 'https://www.facebook.com/marketplace/profile/100012345678/'], [$t2['id'], $t2['type'], $t2['source'], $t2['url']]);
        $this->report($t2['id'], true, ['source' => 'profile', 'fbUserId' => '100012345678', 'listings' => [
            ['id' => '777777', 'title' => 'Water pump', 'price' => '₱1,200'], ['id' => '999999', 'title' => 'Sofa set', 'price' => '₱9,000'],
        ]])->assertOk();
        $pump->refresh();
        $this->assertSame(['777777', true, FbmImport::itemUrl('777777')], [$pump->fbListingId, (bool) $pump->needsDetails, $pump->listingUrl]);
        $this->assertSame(2, FbmListing::count());
        $this->assertNull(FbmListing::where('fbListingId', '999999')->first());
        $row->refresh();
        $this->assertSame(['inbox', 2, 2, null], [$row->importState, (int) $row->importCounts['listings'], (int) $row->importCounts['newListings'], $row->importNote]);
        $this->assertArrayNotHasKey('mineProfile', (array) $row->values);

        // 3. the inbox, then each listing's page: one of them is someone else's (it has "Message seller"): taken out
        $t3 = $this->nextLater()['task'];
        $this->assertSame('mp_inbox', $t3['type']);
        $this->report($t3['id'], true, ['threads' => [['key' => '931', 'url' => 'https://www.facebook.com/messages/t/931/', 'name' => 'Ana', 'title' => 'Corn sheller', 'snippet' => 'Hm po?', 'unread' => false, 'role' => 'selling', 'when' => '1d']]])->assertOk();
        $ana = FbmThread::where('threadKey', '931')->first();
        $corn = FbmListing::where('fbListingId', '555555')->first();
        $this->assertSame($corn->id, (int) $ana->listingId);
        $this->report($this->nextLater()['task']['id'], true, ['messages' => [['from' => 'them', 'text' => 'Hm po?']]])->assertOk();
        $t5 = $this->nextLater()['task'];
        $this->assertSame('md-' . $pump->id, $t5['id']);
        $this->report($t5['id'], true, ['description' => 'Gumagana pa.', 'mine' => true])->assertOk();
        $t6 = $this->nextLater()['task'];
        $this->assertSame('md-' . $corn->id, $t6['id']);
        $this->report($t6['id'], true, ['description' => 'Not mine', 'photos' => ['https://scontent.xx.fbcdn.net/v/c.jpg'], 'mine' => false])->assertOk();
        $this->assertSame(['active', 'deleted'], [$pump->fresh()->delete_status, $corn->fresh()->delete_status]);
        $this->assertNull($ana->fresh()->listingId);
        $this->assertStringContainsString('"Corn sheller" was taken out', (string) FbmLog::where('usersId', $this->uid())->latest('id')->value('message'));
        $this->assertSame('Gumagana pa.', $pump->fresh()->description);
    }

    public function test_when_facebook_shows_no_listing_the_import_says_what_the_page_showed_and_reads_them_again_later(): void
    {
        $this->version = '1.14.1';
        $admin = $this->admin();
        $this->paired();
        $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->assertOk();
        $this->travelTo(Carbon::parse('2026-11-25 10:00:00', 'Asia/Manila'));

        // Facebook opened its Marketplace feed instead: nothing read there, tried again
        $t0 = $this->next()['task'];
        $this->report($t0['id'], false, [], ['code' => 'wrong_page', 'message' => 'Facebook opened /marketplace/ instead of your "Your listings" page: nothing was read there.'])->assertOk();
        $this->assertSame(['listings', 1], [FbmSetting::where('usersId', $this->uid())->value('importState'), (int) FbmSetting::where('usersId', $this->uid())->value('importTries')]);
        $this->assertSame(0, FbmListing::count());

        // none of yours (even with your Facebook id: the profile never brings one in): the note says what the page showed
        $t1 = $this->nextLater()['task'];
        $this->assertSame(FbmImport::MINE_URL, $t1['url']);
        $this->report($t1['id'], true, ['listings' => [], 'fbUserId' => '100012345678',
            'seen' => ['path' => '/marketplace/you/selling', 'links' => 0, 'photos' => 3, 'prices' => 0, 'buttons' => 0, 'heads' => ['Your listings'], 'words' => 'Selling  Your listings Sort by']])->assertOk();
        $row = FbmSetting::where('usersId', $this->uid())->first();
        $this->assertSame('inbox', $row->importState);
        $this->assertSame('No listings of yours were found on Facebook (Your listings showed none). What Your listings showed: page /marketplace/you/selling; 0 listing links, 3 photos, 0 prices, 0 "Mark as sold" buttons; headings "Your listings"; its words begin "Selling Your listings Sort by".', $row->importNote);
        $this->assertSame($row->importNote, $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->json('data.status.import.note'));
        $this->assertStringContainsString('What the page showed: page /marketplace/you/selling', (string) FbmLog::where('usersId', $this->uid())->where('kind', 'error')->latest('id')->value('message'));

        // the whole inbox: more than 80 chats are kept
        $t2 = $this->nextLater()['task'];
        $threads = [];
        for ($i = 1; $i <= 120; $i++) {
            $threads[] = ['key' => (string) (5000 + $i), 'url' => 'https://www.facebook.com/messages/t/' . (5000 + $i) . '/', 'name' => 'Buyer ' . $i, 'title' => 'Item ' . $i,
                'snippet' => 'Hi po', 'unread' => false, 'role' => 'selling', 'when' => '3d'];
        }
        $this->report($t2['id'], true, ['threads' => $threads])->assertOk();
        $this->assertSame(120, FbmThread::count());
        $this->assertSame('chats', $row->fresh()->importState);

        // an import that brought in no listing reads them again (2026_12_23_920000), then the inbox again
        (require base_path('database/migrations/2026_12_23_920000_fb_marketplace_listings_again.php'))->up();
        $row->refresh();
        $this->assertSame(['listings', null, 0, null], [$row->importState, $row->importNote, (int) $row->importTries, $row->importDoneAt]);
        $t3 = $this->nextLater()['task'];
        $this->assertSame(['mp_mine', FbmImport::MINE_URL], [$t3['type'], $t3['url']]);
        $this->report($t3['id'], true, ['listings' => [['id' => '888888', 'title' => 'Kalabaw cart', 'price' => '₱20,000', 'status' => 'Active']],
            'seen' => ['path' => '/marketplace/you/selling', 'cardCount' => 3, 'ownCount' => 1, 'cards' => [
                ['title' => 'Kalabaw cart', 'price' => '₱20,000', 'own' => true, 'why' => 'control "Mark as sold"', 'lines' => ['Kalabaw cart']],
                ['title' => 'Sofa set', 'price' => '₱9,000', 'own' => false, 'why' => ''], ['title' => 'Old TV <b>', 'price' => '₱1,000', 'own' => false],
            ]]])->assertOk();
        $this->assertSame('inbox', $row->fresh()->importState);
        $this->assertStringContainsString('Your listings read: 1 on Facebook, 1 new here (2 other card(s) on the page were not yours).', (string) FbmLog::where('usersId', $this->uid())->where('kind', 'import')->latest('id')->value('message'));
        $seenList = $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->json('data.status.import.sketch');
        $this->assertSame([3, 1, 3, true, 'control "Mark as sold"', false, 'Old TV <b>'], [$seenList['cardCount'], $seenList['ownCount'], count($seenList['cards']),
            $seenList['cards'][0]['own'], $seenList['cards'][0]['why'], $seenList['cards'][1]['own'], $seenList['cards'][2]['title']]);
        $this->assertArrayNotHasKey('lines', $seenList['cards'][0]);
        FbmSetting::where('usersId', $this->uid())->update(['importState' => 'done']);
        (require base_path('database/migrations/2026_12_23_920000_fb_marketplace_listings_again.php'))->up();
        $this->assertSame('done', FbmSetting::where('usersId', $this->uid())->value('importState')); // (one that brought some in is left alone)

        // 1.13.1 took other sellers' listings: every one brought in is taken out (2026_12_23_930000), ours stay, and the listings are read again
        $ours = $this->listing(['title' => 'Rice thresher', 'status' => 'listed', 'fbListingId' => '121212']);
        $cart = FbmListing::where('fbListingId', '888888')->first();
        $cart->forceFill(['photos' => [['path' => 'studio/1/marketplace/cart.jpg', 'mime' => 'image/jpeg', 'name' => 'facebook-1.jpg', 'sizeBytes' => 10]]])->save();
        FbmThread::where('threadKey', '5001')->update(['listingId' => $cart->id]);
        (require base_path('database/migrations/2026_12_23_930000_fb_marketplace_only_yours.php'))->up();
        $this->assertSame(['deleted', 'active'], [$cart->fresh()->delete_status, $ours->fresh()->delete_status]);
        $this->assertNull(FbmThread::where('threadKey', '5001')->value('listingId'));
        $row->refresh();
        $this->assertSame(['listings', null, null], [$row->importState, $row->importCounts, $row->importNote]);
        $this->assertStringContainsString('1 listing(s) brought in from Facebook were taken out', (string) FbmLog::where('usersId', $this->uid())->latest('id')->value('message'));
        $tm = $this->nextLater()['task'];
        $this->assertSame('mp_mine', $tm['type']);

        // 1.13.2 took only 1 of the user's listings: every import reads Your listings again (2026_12_23_940000), nothing taken out
        $kept = FbmListing::create(['usersId' => $this->uid(), 'title' => 'Corn sheller', 'price' => 8000, 'status' => 'listed', 'photos' => [], 'importedAt' => $this->now(), 'delete_status' => 'active']);
        FbmSetting::where('usersId', $this->uid())->update(['importState' => 'done', 'importStepAt' => null]);
        (require base_path('database/migrations/2026_12_23_940000_fb_marketplace_listings_read_again.php'))->up();
        $this->assertSame(['listings', 'active'], [FbmSetting::where('usersId', $this->uid())->value('importState'), $kept->fresh()->delete_status]);

        // 1.13.3 left out a listing with its old price crossed out beside the new one ("PHP21,000PHP23,000"): the first price is its price,
        // and Facebook's "Tip: Renew your listing?" line is never a title
        $this->assertSame([21000.0, 1500.0, 2500.0, 5.0], [FbmImport::price('PHP21,000PHP23,000'), FbmImport::price('₱1.5k'), FbmImport::price('PHP2,500 PHP3,000'), FbmImport::price('₱5 km')]);
        // (the read handed out above comes back now)
        $this->report($tm['id'], true, ['listings' => [
            ['title' => 'DC Solar Pump 1500w', 'price' => 'PHP21,000PHP23,000', 'status' => 'Active'],
            ['title' => 'Tip: Renew your listing?', 'price' => 'PHP90,000', 'status' => 'Active'],
            ['title' => 'Corn sheller', 'price' => 'PHP8,000', 'status' => 'Sold'],
        ]])->assertOk();
        $pump = FbmListing::active()->where('title', 'DC Solar Pump 1500w')->first();
        $this->assertSame([21000.0, 'sold'], [(float) $pump->price, $kept->fresh()->status]);
        $this->assertNull(FbmListing::where('title', 'like', 'Tip:%')->first());
        $this->assertSame(1, FbmListing::active()->where('title', 'Corn sheller')->count()); // matched, never brought in twice

        // one brought in before under Facebook's tip is taken out, the others stay, and the listings are read again (2026_12_23_950000)
        $tip = FbmListing::create(['usersId' => $this->uid(), 'title' => 'Tip: Renew your listing?', 'price' => 90000, 'status' => 'listed', 'photos' => [],
            'importedAt' => $this->now(), 'delete_status' => 'active']);
        FbmThread::where('threadKey', '5002')->update(['listingId' => $tip->id]);
        $mine = FbmListing::create(['usersId' => $this->uid(), 'title' => 'Tip: keep it dry', 'price' => 10, 'status' => 'listed', 'photos' => [], 'delete_status' => 'active']); // one DS AXIS put up
        FbmSetting::where('usersId', $this->uid())->update(['importState' => 'done', 'importStepAt' => null]);
        (require base_path('database/migrations/2026_12_23_950000_fb_marketplace_listings_old_price.php'))->up();
        $this->assertSame(['deleted', 'active', 'active', 'active'], [$tip->fresh()->delete_status, $pump->fresh()->delete_status, $kept->fresh()->delete_status, $mine->fresh()->delete_status]);
        $this->assertNull(FbmThread::where('threadKey', '5002')->value('listingId'));
        $this->assertSame('listings', FbmSetting::where('usersId', $this->uid())->value('importState'));
        $this->assertStringContainsString('1 listing(s) brought in under a line of Facebook\'s', (string) FbmLog::where('usersId', $this->uid())->latest('id')->value('message'));
    }

    public function test_the_ai_reads_your_listings_words_and_brings_in_the_ones_the_extension_missed(): void
    {
        $this->version = '1.14.1';
        $this->claude();
        $admin = $this->admin();
        $this->paired();
        $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->assertOk();
        $this->travelTo(Carbon::parse('2026-11-25 10:00:00', 'Asia/Manila'));
        // the user's own page (2026-12-23): 6 listings, 4 with their old price crossed out, Facebook's tips, the ad preview
        $words = implode("\n", ['Keep your listings up to date', 'Your listings', 'ⓘ Tip: Renew your listing?',
            'DC Solar Pump (Branded not Generic, Matibay) 1500w ~ 60m3/h (malakas) 2hp', 'PHP21,000 ~~PHP23,000~~', 'Active · Listed on 23/11', 'Listed on Marketplace · 57 clicks on listing ⓘ', 'Mark as sold Promote now Share …',
            'Solar Pump Irrigation Package Installation (malakas kahit maulap)', 'PHP90,000 ~~PHP95,000~~', 'Active · Listed on 23/11', 'Mark as sold Promote now Share …',
            'Brand New Samsung Mophie Essentials 30w Type C/A Charger (orig price 1200Php)', 'PHP6 ~~PHP800~~', 'Sold · Listed on 20/11/2025', 'Mark as available Share …',
            'Brand New Samsung ITFIT T12 Wireless Earbuds (Orig Price 2.8k)', 'PHP1,500', 'Active · Listed on 20/11/2025', 'Mark as sold Promote now Share …',
            'Android Colored E-Ink Onyx Boox Nova Air 7.8" (Orig Price is 29.8k)', 'PHP17,000', 'Active · Listed on 19/11/2025', 'Mark as sold Promote again Share …',
            'Gaming Phone - Red Magic 8s Pro - No issues (Orig Price is 53k)', 'PHP20 ~~$23,000~~', 'Sold · Listed on 19/11/2025', 'Mark as available Share …',
            'Marketplace profile', 'John Tugare', '4 active listings', 'Promote your listings to reach more buyers', 'John Tugare listed an item.',
            'DC Solar Pump (Branded not Generic, Matibay) 1500w ~ 60m3/h (malakas) 2hp', 'PHP21,000', 'Like', 'Share']);
        $ai = ['listings' => [
            ['title' => 'DC Solar Pump (Branded not Generic, Matibay) 1500w ~ 60m3/h (malakas) 2hp', 'price' => 'PHP21,000', 'status' => 'Active', 'listed' => '23/11'],
            ['title' => 'Solar Pump Irrigation Package Installation (malakas kahit maulap)', 'price' => 'PHP90,000', 'status' => 'Active', 'listed' => '23/11'],
            ['title' => 'Brand New Samsung Mophie Essentials 30w Type C/A Charger (orig price 1200Php)', 'price' => 'PHP6', 'status' => 'Sold', 'listed' => '20/11/2025'],
            ['title' => 'Brand New Samsung ITFIT T12 Wireless Earbuds (Orig Price 2.8k)', 'price' => 'PHP1,500', 'status' => 'Active', 'listed' => '20/11/2025'],
            ['title' => 'Android Colored E-Ink Onyx Boox Nova Air 7.8" (Orig Price is 29.8k)', 'price' => 'PHP17,000', 'status' => 'Active', 'listed' => '19/11/2025'],
            ['title' => 'Gaming Phone - Red Magic 8s Pro - No issues (Orig Price is 53k)', 'price' => 'PHP20', 'status' => 'Sold', 'listed' => '19/11/2025'],
            // never: one the page does not show, Facebook's tip, the ad preview again
            ['title' => 'iPhone 15 Pro Max', 'price' => 'PHP50,000', 'status' => 'Active'], ['title' => 'Tip: Renew your listing?', 'price' => '', 'status' => ''],
            ['title' => 'DC Solar Pump (Branded not Generic, Matibay) 1500w ~ 60m3/h (malakas) 2hp', 'price' => 'PHP21,000', 'status' => ''],
        ]];
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->answer($ai))->push(['error' => ['message' => 'Overloaded']], 529),
            'scontent.xx.fbcdn.net/*' => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']), '*' => Http::response('nope', 500)]);
        // every listing photo on the page with the words right after it (1.13.5); the ad preview's photo of the pump comes after the pump's own
        $photos = [
            ['src' => 'https://scontent.xx.fbcdn.net/v/pump.jpg', 'near' => ['Tip: Renew your listing?', 'DC Solar Pump (Branded not Generic, Matibay) 1500w ~ 60m3/h (malakas) 2hp', 'PHP21,000', '~~PHP23,000~~']],
            ['src' => 'https://scontent.xx.fbcdn.net/v/irrigation.jpg', 'near' => ['Solar Pump Irrigation Package Installation (malakas kahit maulap)', 'PHP90,000']],
            ['src' => 'https://scontent.xx.fbcdn.net/v/mophie.jpg', 'near' => ['Brand New Samsung Mophie Essentials 30w Type C/A Charger (orig price 1200Php)', 'PHP6']],
            ['src' => 'https://scontent.xx.fbcdn.net/v/onyx.jpg', 'near' => ['Tip: Renew your listing?', 'Android Colored E-Ink Onyx Boox Nova Air 7.8" (Orig Price is 29.8k)']],
            ['src' => 'https://evil.test/redmagic.jpg', 'near' => ['Gaming Phone - Red Magic 8s Pro - No issues (Orig Price is 53k)']],
            ['src' => 'https://scontent.xx.fbcdn.net/v/ad.jpg', 'near' => ['DC Solar Pump (Branded not Generic, Matibay) 1500w ~ 60m3/h (malakas) 2hp', 'PHP21,000']],
        ];

        // the extension read 2 of the 6 cards (one with its address) and sends the page's words
        $t1 = $this->next()['task'];
        $this->assertSame('mp_mine', $t1['type']);
        $this->report($t1['id'], true, ['source' => 'selling', 'fbUserId' => '100012345678', 'text' => $words, 'photos' => $photos, 'listings' => [
            ['id' => '424242', 'title' => 'Brand New Samsung ITFIT T12 Wireless Earbuds (Orig Price 2.8k)', 'price' => 'PHP1,500', 'status' => 'Active', 'image' => 'https://scontent.xx.fbcdn.net/v/earbuds.jpg'],
            ['title' => 'Android Colored E-Ink Onyx Boox Nova Air 7.8" (Ori', 'price' => 'PHP17,000', 'status' => 'Active'],
        ]])->assertOk();
        // a card whose photo the extension missed gets the one shown with its title
        $this->assertSame(['https://scontent.xx.fbcdn.net/v/onyx.jpg'], FbmListing::where('title', 'like', 'Android Colored%')->first()->photoUrls);
        $this->assertSame(2, FbmListing::count());
        $row = FbmSetting::where('usersId', $this->uid())->first();
        $this->assertSame('listings', $row->importState);
        $this->assertSame($words, $row->values['mineAi']['words']);
        // it waits for the AI (and the manager's settings saved meanwhile keep it)
        FbMarketplace::saveSettings($this->uid(), ['about' => 'Meet-ups at SM Fairview.']);
        $this->assertArrayHasKey('mineAi', (array) FbmSetting::where('usersId', $this->uid())->value('values'));
        $wait = $this->nextLater();
        $this->assertSame([null, 'The AI is reading your listings.'], [$wait['task'], $wait['message']]);
        $im = $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->json('data.status.import');
        $this->assertSame([true, 'The AI is reading your listings'], [$im['aiReading'], $im['stateText']]);

        // fb:marketplace: the AI reads the words; the 4 the extension missed come in, nothing made up, none twice
        $this->artisan('fb:marketplace')->assertExitCode(0);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.anthropic.com') && str_contains((string) json_encode($r->data()), 'PHP21,000 ~~PHP23,000~~'));
        $this->assertSame(6, FbmListing::active()->count());
        $this->assertNull(FbmListing::where('title', 'iPhone 15 Pro Max')->first());
        $this->assertNull(FbmListing::where('title', 'like', 'Tip:%')->first());
        $pump = FbmListing::where('title', 'like', 'DC Solar Pump%')->first();
        $this->assertSame([21000.0, 'listed'], [(float) $pump->price, $pump->status]);
        $this->assertSame(['sold', 'sold'], [FbmListing::where('title', 'like', 'Brand New Samsung Mophie%')->value('status'), FbmListing::where('title', 'like', 'Gaming Phone%')->value('status')]);
        $this->assertSame(20.0, (float) FbmListing::where('title', 'like', 'Gaming Phone%')->value('price'));
        $this->assertSame('424242', FbmListing::where('title', 'like', 'Brand New Samsung ITFIT%')->value('fbListingId'));
        $this->assertSame(1, FbmListing::where('title', 'like', 'Android Colored%')->count()); // the card's cut title is the same listing
        // the AI's listings got the photo shown with their title (the pump its own, not the ad's; never one off Facebook's servers), downloaded the same minute
        foreach (['DC Solar Pump%', 'Solar Pump Irrigation%', 'Brand New Samsung Mophie%', 'Android Colored%'] as $like) {
            $l = FbmListing::where('title', 'like', $like)->first();
            $this->assertSame([1, 'image/jpeg', null], [count((array) $l->photos), $l->photos[0]['mime'] ?? null, $l->photoUrls], $like);
        }
        // (one with its address waits for its own page, which has all its photos)
        $buds = FbmListing::where('fbListingId', '424242')->first();
        $this->assertSame([true, ['https://scontent.xx.fbcdn.net/v/earbuds.jpg']], [(bool) $buds->needsDetails, $buds->photoUrls]);
        Http::assertSent(fn ($r) => $r->url() === 'https://scontent.xx.fbcdn.net/v/pump.jpg');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'ad.jpg') || str_contains($r->url(), 'evil.test'));
        $this->assertSame([], (array) FbmListing::where('title', 'like', 'Gaming Phone%')->first()->photos);
        $row->refresh();
        $this->assertArrayNotHasKey('mineAi', (array) $row->values);
        // 6 new here (2 read by the extension, 4 by the AI), 5 without their address: the profile is looked at next, then the inbox
        $this->assertSame(['listings', true, 6, 6], [$row->importState, $row->values['mineProfile'], (int) $row->importCounts['listings'], (int) $row->importCounts['newListings']]);
        $this->assertStringContainsString('The AI read Your listings: 6 of yours on it, 4 the extension missed, brought in here', (string) FbmLog::where('usersId', $this->uid())->latest('id')->value('message'));
        $sk = $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->json('data.status.import.sketch');
        $this->assertSame([6, 4, null], [$sk['ai']['found'], $sk['ai']['new'], $sk['ai']['error']]);
        $this->assertSame(['mp_mine', 'profile'], [($t2 = $this->nextLater()['task'])['type'], $t2['source']]);
        $this->report($t2['id'], true, ['source' => 'profile', 'listings' => [['id' => '515151', 'title' => 'Gaming Phone - Red Magic 8s Pro - No issues (Orig Price is 53k)', 'price' => 'PHP20']]])->assertOk();
        $this->assertSame('515151', FbmListing::where('title', 'like', 'Gaming Phone%')->value('fbListingId'));

        // the AI cannot answer: what the extension read is kept, and the import goes on
        FbmImport::start($this->uid(), $this->now());
        $this->report($this->nextLater()['task']['id'], true, ['source' => 'selling', 'fbUserId' => '100012345678', 'text' => $words, 'listings' => [
            ['id' => '424242', 'title' => 'Brand New Samsung ITFIT T12 Wireless Earbuds (Orig Price 2.8k)', 'price' => 'PHP1,400', 'status' => 'Active'],
        ]])->assertOk();
        FbmImport::aiReads($this->now());
        $this->assertSame([6, 1400.0], [FbmListing::active()->count(), (float) FbmListing::where('fbListingId', '424242')->value('price')]);
        $this->assertStringContainsString('The AI could not read Your listings', (string) FbmLog::where('usersId', $this->uid())->latest('id')->value('message'));
        $this->assertSame('inbox', FbmSetting::where('usersId', $this->uid())->value('importState'));

        // no answer within a quarter of an hour (fb:marketplace not running): on without it
        FbmImport::start($this->uid(), $this->now());
        $this->report($this->nextLater()['task']['id'], true, ['source' => 'selling', 'text' => $words, 'listings' => []])->assertOk();
        $this->assertSame('The AI is reading your listings.', $this->nextLater()['message']);
        $this->travel(16)->minutes();
        $this->next();
        $this->assertStringContainsString('it did not read the page in time', (string) FbmLog::where('usersId', $this->uid())->where('kind', 'error')->latest('id')->value('message'));
        $this->assertSame('mp_inbox', $this->nextLater()['task']['type']);

        // 1.13.4 brought some in without a photo: those imports read Your listings again (2026_12_23_960000); one whose listings all have photos is left alone
        FbmSetting::where('usersId', $this->uid())->update(['importState' => 'done', 'importStepAt' => null]);
        (require base_path('database/migrations/2026_12_23_960000_fb_marketplace_listing_photos.php'))->up();
        $this->assertSame('listings', FbmSetting::where('usersId', $this->uid())->value('importState')); // (the Gaming Phone has none)
        FbmListing::where('title', 'like', 'Gaming Phone%')->update(['photoUrls' => json_encode(['https://scontent.xx.fbcdn.net/v/rm.jpg'])]);
        FbmSetting::where('usersId', $this->uid())->update(['importState' => 'done']);
        (require base_path('database/migrations/2026_12_23_960000_fb_marketplace_listing_photos.php'))->up();
        $this->assertSame('done', FbmSetting::where('usersId', $this->uid())->value('importState'));
        $this->assertSame('', FbmImport::photoFor('Something else', FbmImport::photoList($photos)));
    }

    public function test_inbox_rows_without_their_address_messengers_marketplace_chats_and_the_ai_reading_the_inbox_page(): void
    {
        // 2026-12-23, the user: "the inbox is not being pulled": 1.13.x took only the chats that link to their own page
        $this->claude();
        $admin = $this->admin();
        $this->paired();
        $rice = $this->listing(['status' => 'listed', 'fbListingId' => '111111']);
        $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->assertOk();
        $this->travelTo(Carbon::parse('2026-11-25 10:00:00', 'Asia/Manila'));
        // (Your listings went: the inbox is next)
        FbMarketplace::row($this->uid())->forceFill(['importState' => 'inbox', 'importStartedAt' => $this->now(), 'listingsReadAt' => $this->now()])->save();
        $values = fn () => (array) FbmSetting::where('usersId', $this->uid())->first()->values;

        // 1. the import looks at the inbox page, and at Messenger's Marketplace chats when it shows no chat with its address
        $t1 = $this->next()['task'];
        $this->assertSame(['mx-' . $this->uid(), 'mp_inbox', FbMarketplace::INBOX_URL, FbMarketplace::MESSENGER_URL], [$t1['id'], $t1['type'], $t1['url'], $t1['alsoUrl']]);
        // the inbox page's rows open the chat in a small box: no address, only the row to press
        $this->report($t1['id'], true, ['source' => 'inbox', 'seenAll' => [['kind' => 'inbox', 'path' => '/marketplace/inbox/', 'links' => 0, 'rows' => 2, 'found' => 2, 'bare' => 2, 'tabs' => ['Selling', 'Buying']]], 'threads' => [
            ['key' => 'p-maria', 'url' => '', 'name' => 'Maria Santos', 'title' => 'Rice thresher', 'snippet' => 'Last price po?', 'unread' => true, 'role' => 'selling', 'when' => '2h', 'open' => ['name' => 'Maria Santos', 'title' => 'Rice thresher']],
            ['key' => 'p-juan', 'url' => '', 'name' => 'Juan Cruz', 'title' => 'Old bike', 'snippet' => 'You: Sige po', 'role' => 'selling', 'when' => 'Nov 5', 'open' => ['name' => 'Juan Cruz', 'title' => 'Old bike']],
            // never: a row without its address that is not a row's key, nor one without a name to press
            ['key' => '777', 'url' => '', 'name' => 'Nobody', 'open' => ['name' => 'Nobody']],
            ['key' => 'p-x', 'url' => '', 'name' => 'X'],
        ]])->assertOk();
        $this->assertSame(2, FbmThread::count());
        $maria = FbmThread::where('buyerName', 'Maria Santos')->first();
        $this->assertSame(['p-maria', '', true, true, $rice->id, 'selling'], [$maria->threadKey, (string) $maria->threadUrl, (bool) $maria->importRead, (bool) $maria->needsRead, (int) $maria->listingId, $maria->role]);
        $this->assertTrue(FbMarketplace::canOpen($maria));
        $row = FbmSetting::where('usersId', $this->uid())->first();
        $this->assertSame(['chats', 'inbox', 2], [$row->importState, $row->values['inboxSource'], (int) $row->importCounts['chats']]);
        $seen = $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->json('data.status.import.inbox');
        $this->assertSame([2, 'inbox', 2, 'inbox'], [$seen['found'], $seen['source'], $seen['pages'][0]['bare'], $seen['pages'][0]['kind']]);

        // 2. each chat is opened from its row; once open it shows its address, its key from then on
        $t2 = $this->nextLater()['task'];
        $this->assertSame(['mt-' . $maria->id, 'mp_thread', FbMarketplace::INBOX_URL, ['name' => 'Maria Santos', 'title' => 'Rice thresher', 'role' => 'selling']], [$t2['id'], $t2['type'], $t2['url'], $t2['open']]);
        $this->report($t2['id'], true, ['url' => 'https://www.facebook.com/messages/t/901/', 'name' => 'Maria Santos', 'messages' => [['from' => 'them', 'text' => 'Available pa po?'], ['from' => 'them', 'text' => 'Last price po?']]])->assertOk();
        $maria->refresh();
        $this->assertSame(['901', 'https://www.facebook.com/messages/t/901/', true, null], [$maria->threadKey, $maria->threadUrl, (bool) $maria->unanswered, $maria->runStatus]);
        $juan = FbmThread::where('threadKey', 'p-juan')->first();
        $t3 = $this->nextLater()['task'];
        $this->assertSame(['mt-' . $juan->id, 'Juan Cruz'], [$t3['id'], $t3['open']['name']]);
        $this->report($t3['id'], true, ['messages' => [['from' => 'them', 'text' => 'Magkano?'], ['from' => 'me', 'text' => 'Sige po']]])->assertOk();
        $this->assertSame(['p-juan', false], [$juan->fresh()->threadKey, (bool) $juan->fresh()->unanswered]);
        $this->assertNull($this->nextLater()['task']);
        $this->assertSame('done', FbmSetting::where('usersId', $this->uid())->value('importState'));

        // 3. the regular reads: only where the chats were; a row without its address is the same chat again
        $this->on();
        $this->travel(30)->minutes();
        $t4 = $this->next()['task'];
        $this->assertSame(['mi-' . $this->uid(), FbMarketplace::INBOX_URL], [$t4['id'], $t4['url']]);
        $this->assertArrayNotHasKey('alsoUrl', $t4);
        $this->report($t4['id'], true, ['source' => 'inbox', 'threads' => [
            ['key' => 'p-maria', 'url' => '', 'name' => 'Maria Santos', 'title' => 'Rice thresher', 'snippet' => '12k na lang po?', 'unread' => true, 'role' => 'selling', 'open' => ['name' => 'Maria Santos', 'title' => 'Rice thresher']],
        ]])->assertOk();
        $this->assertSame(2, FbmThread::count());
        $this->assertSame(['901', true], [$maria->fresh()->threadKey, (bool) $maria->fresh()->needsRead]);
        $t5 = $this->nextLater()['task'];
        $this->assertSame(['mt-' . $maria->id, 'https://www.facebook.com/messages/t/901/'], [$t5['id'], $t5['url']]);
        $this->assertArrayNotHasKey('open', $t5);
        $this->report($t5['id'], true, ['messages' => [['from' => 'them', 'text' => 'Last price po?'], ['from' => 'them', 'text' => '12k na lang po?']]])->assertOk();

        // 4. the inbox page shows none now: both pages next time, and Messenger has them
        $this->travel(30)->minutes();
        $t6 = $this->next()['task'];
        $this->report($t6['id'], true, ['source' => 'inbox', 'threads' => [], 'seen' => ['kind' => 'inbox', 'path' => '/marketplace/inbox/', 'links' => 0, 'rows' => 0, 'words' => 'Marketplace']])->assertOk();
        $this->assertArrayNotHasKey('inboxSource', $values());
        $this->assertArrayNotHasKey('inboxAi', $values());   // (no words to read)
        $this->travel(30)->minutes();
        $t7 = $this->next()['task'];
        $this->assertSame([FbMarketplace::INBOX_URL, FbMarketplace::MESSENGER_URL], [$t7['url'], $t7['alsoUrl']]);
        $this->report($t7['id'], true, ['source' => 'messenger', 'threads' => [
            ['key' => '5501', 'url' => 'https://www.facebook.com/messages/t/5501/', 'name' => 'Pedro Lim', 'title' => 'Mountain bike', 'snippet' => 'Is this still available?', 'unread' => true],
            ['key' => '5502', 'url' => 'https://www.facebook.com/messages/t/5502/', 'name' => 'Lito Ramos', 'title' => 'Rice thresher', 'snippet' => 'Pwede COD?', 'unread' => true],
        ]])->assertOk();
        $pedro = FbmThread::where('threadKey', '5501')->first();
        $lito = FbmThread::where('threadKey', '5502')->first();
        $this->assertSame(['messenger', 'unsure', null, 'messenger', true], [$values()['inboxSource'], $pedro->role, $pedro->listingId, $pedro->context['source'], (bool) $pedro->needsRead]);
        $this->assertSame(['selling', $rice->id], [$lito->role, (int) $lito->listingId]);
        // a chat in Messenger about none of your listings may be one you buy: no flow answers it by itself
        $this->simpleFlow();
        $this->assertNull(FbMarketplace::flowFor($pedro));
        $this->assertNotNull(FbMarketplace::flowFor($lito));
        FbmThread::whereIn('id', [$pedro->id, $lito->id])->update(['needsRead' => false]);

        // 5. no chat could be picked out, but the page had words: the AI reads them (fb:marketplace), only names they show
        $words = implode("\n", ['Chats', 'Marketplace', 'Selling', 'Buying', 'Ana Reyes · Water pump', 'Magkano po?', '3h', 'Ben Cruz · Hand tractor', 'You: Sige po', 'Yesterday']);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->answer(['chats' => [
            ['name' => 'Ana Reyes', 'title' => 'Water pump', 'last' => 'Magkano po?', 'when' => '3h', 'unread' => true],
            ['name' => 'Ben Cruz', 'title' => 'Hand tractor', 'last' => 'You: Sige po', 'when' => 'Yesterday', 'unread' => false],
            ['name' => 'Selling', 'title' => '', 'last' => ''], ['name' => 'Carlo Dee', 'title' => 'Bike', 'last' => 'Hi'],
        ]])), '*' => Http::response('nope', 500)]);
        $this->travel(30)->minutes();
        $t8 = $this->next()['task'];
        $this->assertSame(FbMarketplace::MESSENGER_URL, $t8['url']);
        $this->report($t8['id'], true, ['source' => 'messenger', 'threads' => [], 'text' => $words,
            'seen' => ['kind' => 'messenger', 'path' => '/messages/', 'folder' => true, 'links' => 0, 'rows' => 0, 'words' => 'Chats Marketplace']])->assertOk();
        $this->assertSame($words, $values()['inboxAi']['words']);
        $this->travel(11)->minutes();   // (the next read is due, the AI's read not late yet: a quarter of an hour)
        $this->assertSame([null, 'The AI is reading your Marketplace inbox.'], [($w = $this->next())['task'], $w['message']]);
        $this->assertTrue($this->actingAs($admin)->getJson(route('fb-marketplace.data'))->json('data.status.import.aiReading'));
        $this->assertSame(1, FbmImport::aiReads($this->now()));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.anthropic.com') && str_contains((string) json_encode($r->data()), 'Ana Reyes'));
        $this->assertSame(6, FbmThread::count());
        $this->assertNull(FbmThread::where('buyerName', 'Carlo Dee')->first());
        $this->assertNull(FbmThread::where('buyerName', 'Selling')->first());
        $ana = FbmThread::where('buyerName', 'Ana Reyes')->first();
        $this->assertSame([true, '', 'unsure', true, 'Magkano po?'], [str_starts_with($ana->threadKey, 'a-'), (string) $ana->threadUrl, $ana->role, (bool) $ana->needsRead, $ana->snippet]);
        $v = $values();
        $this->assertSame(['messenger', 2, 2, null], [$v['inboxSource'], $v['inboxSeen']['ai']['found'], $v['inboxSeen']['ai']['new'], $v['inboxSeen']['ai']['error']]);
        $this->assertArrayNotHasKey('inboxAi', $v);
        $seen = $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->json('data.status.import.inbox');
        $this->assertSame([2, 'messenger'], [$seen['ai']['found'], $seen['pages'][0]['kind']]);
        // its chats are opened from their row in Messenger, and learn their address
        $t9 = $this->nextLater()['task'];
        $this->assertSame(['mt-' . $ana->id, FbMarketplace::MESSENGER_URL, ['name' => 'Ana Reyes', 'title' => 'Water pump', 'role' => '']], [$t9['id'], $t9['url'], $t9['open']]);
        $this->report($t9['id'], true, ['url' => 'https://www.facebook.com/messages/t/7001/', 'messages' => [['from' => 'them', 'text' => 'Magkano po?']]])->assertOk();
        $this->assertSame(['7001', 'https://www.facebook.com/messages/t/7001/'], [$ana->fresh()->threadKey, $ana->fresh()->threadUrl]);
        FbmThread::where('buyerName', 'Ben Cruz')->update(['needsRead' => false]);
        // the same words again: not read by the AI again
        $this->travel(30)->minutes();
        $t10 = $this->next()['task'];
        $this->assertSame('mp_inbox', $t10['type']);
        $this->report($t10['id'], true, ['source' => 'messenger', 'threads' => [], 'text' => $words])->assertOk();
        $this->assertArrayNotHasKey('inboxAi', $values());

        // 6. the inbox again for every import (2026_12_23_970000), and a listing with only the small cover gets its page read again
        FbmSetting::where('usersId', $this->uid())->update(['importState' => 'done']);
        $cover = $this->listing(['title' => 'Water pump', 'status' => 'listed', 'fbListingId' => '333333', 'importedAt' => $this->now(), 'needsDetails' => false,
            'photos' => [['path' => 'studio/fbm/none.jpg', 'name' => 'facebook-1.jpg', 'mime' => 'image/jpeg', 'sizeBytes' => 900, 'w' => 160, 'h' => 160]]]);
        $full = $this->listing(['title' => 'Hand tractor', 'status' => 'listed', 'fbListingId' => '444444', 'importedAt' => $this->now(), 'needsDetails' => false,
            'photos' => [['path' => 'a.jpg', 'name' => 'facebook-1.jpg', 'w' => 960], ['path' => 'b.jpg', 'name' => 'facebook-2.jpg', 'w' => 960]]]);
        (require base_path('database/migrations/2026_12_23_970000_fb_marketplace_inbox_again.php'))->up();
        $row = FbmSetting::where('usersId', $this->uid())->first();
        $this->assertSame(['inbox', null], [$row->importState, $row->inboxReadAt]);
        $this->assertSame([], array_intersect(array_keys((array) $row->values), ['inboxSource', 'inboxSeen', 'inboxAi', 'inboxAiHash']));
        $this->assertSame([true, false], [(bool) $cover->fresh()->needsDetails, (bool) $full->fresh()->needsDetails]);
        $this->assertStringContainsString('Sharer extension 1.14.0', (string) FbmLog::where('usersId', $this->uid())->latest('id')->value('message'));
        $t11 = $this->nextLater()['task'];
        $this->assertSame(['mx-' . $this->uid(), FbMarketplace::MESSENGER_URL], [$t11['id'], $t11['alsoUrl']]);
        // the import waits for the AI's read of the words too; when the AI cannot answer, it goes on with the chats
        $this->report($t11['id'], true, ['source' => 'inbox', 'threads' => [], 'text' => $words])->assertOk();
        $row = FbmSetting::where('usersId', $this->uid())->first();
        $this->assertSame(['inbox', true, true], [$row->importState, $row->values['inboxAi']['import'], $row->values['inboxAi']['first']]);
        $this->assertSame('The AI is reading your Marketplace inbox.', $this->nextLater()['message']);
        $this->assertSame('The AI is reading your Marketplace inbox', $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->json('data.status.import.stateText'));
        FbmImport::aiReads($this->now());   // (no answer left in the fake)
        $this->assertSame('chats', FbmSetting::where('usersId', $this->uid())->value('importState'));
        $this->assertStringContainsString('The AI could not read your Marketplace inbox', (string) FbmLog::where('usersId', $this->uid())->where('kind', 'error')->latest('id')->value('message'));
        // the page's own photos take the cover's place; a listing with its photos keeps them
        FbmImport::reportItem($this->uid(), $cover->fresh(), true, '', '', ['photos' => ['https://scontent.xx.fbcdn.net/v/p1.jpg', 'https://scontent.xx.fbcdn.net/v/p2.jpg']], $this->now());
        $cover->refresh();
        $this->assertSame([[], ['https://scontent.xx.fbcdn.net/v/p1.jpg', 'https://scontent.xx.fbcdn.net/v/p2.jpg'], false], [(array) $cover->photos, $cover->photoUrls, (bool) $cover->needsDetails]);
        FbmImport::reportItem($this->uid(), $full->fresh(), true, '', '', ['photos' => ['https://scontent.xx.fbcdn.net/v/p3.jpg']], $this->now());
        $this->assertSame([2, null], [count((array) $full->fresh()->photos), $full->fresh()->photoUrls]);
    }

    public function test_chats_on_mysqls_json_their_time_and_order_as_facebook_shows_them_the_item_and_the_ai_reading_a_chat(): void
    {
        // 2026-12-23, the user: "the inbox was pulled but i think when i opened it, it did not show the message as well as the item
        // being referred to. also it is not arrange it says 19 minutes ago on the latest but those are old inbox items"
        $this->claude();
        $admin = $this->admin();
        $this->paired();
        $rice = $this->listing(['status' => 'listed', 'fbListingId' => '111111']);
        $this->simpleFlow();
        $pump = $this->listing(['title' => 'Solar water pump 1500w', 'status' => 'listed', 'fbListingId' => '222222']);
        $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->assertOk();
        FbMarketplace::row($this->uid())->forceFill(['importState' => 'inbox', 'importStartedAt' => $this->now(), 'listingsReadAt' => $this->now()])->save();
        // a chat 1.14.0 brought in with the "19m" on the buyer's picture for its time, never read
        $ana = $this->thread(['threadKey' => 'p-ana', 'threadUrl' => '', 'buyerName' => 'Ana Reyes', 'listingTitle' => null, 'lastMessageAt' => $this->now()->subMinutes(19),
            'importedAt' => $this->now(), 'needsRead' => true, 'importRead' => true]);
        // MySQL keeps a JSON column's text with a space after each ":": the LIKE 1.14.0 looked for never matched there, so no such chat was read
        DB::table('fbm_threads')->where('id', $ana->id)->update(['context' => '{"open": {"name": "Ana Reyes", "title": ""}, "source": "inbox", "before": true}']);
        $this->assertSame(0, FbmThread::where('context', 'like', '%"open":{"name"%')->count());
        $this->assertSame([$ana->id], FbMarketplace::openable(FbmThread::query())->pluck('id')->all());

        // 1. the whole inbox: each chat's time as it shows (never "19m"), kept in its order, the newest first
        $t1 = $this->next()['task'];
        $this->assertSame('mx-' . $this->uid(), $t1['id']);
        $this->report($t1['id'], true, ['source' => 'inbox', 'threads' => [
            ['key' => 'p-juan', 'url' => '', 'name' => 'Juan Dela Cruz', 'title' => '', 'alt' => 'Solar water pump 1500w', 'snippet' => 'Is this still available?', 'unread' => true, 'role' => 'selling', 'when' => '5h', 'open' => ['name' => 'Juan Dela Cruz', 'title' => '']],
            ['key' => 'p-ana', 'url' => '', 'name' => 'Ana Reyes', 'title' => '', 'snippet' => 'Pwede meet up?', 'role' => 'selling', 'when' => '2w', 'open' => ['name' => 'Ana Reyes', 'title' => '']],
            ['key' => 'p-ben', 'url' => '', 'name' => 'Ben Cruz', 'title' => 'Rice thresher', 'snippet' => 'You: Sige po', 'role' => 'selling', 'when' => '', 'open' => ['name' => 'Ben Cruz', 'title' => 'Rice thresher']],
            ['key' => 'p-carlo', 'url' => '', 'name' => 'Carlo Dee', 'title' => 'Old bike', 'snippet' => 'Last price?', 'role' => 'selling', 'when' => 'Nov 20', 'open' => ['name' => 'Carlo Dee', 'title' => 'Old bike']],
        ]])->assertOk();
        $juan = FbmThread::where('threadKey', 'p-juan')->first();
        $ben = FbmThread::where('threadKey', 'p-ben')->first();
        $carlo = FbmThread::where('threadKey', 'p-carlo')->first();
        // (the row shows no item, its picture is named after one of your listings)
        $this->assertSame([$pump->id, 'Solar water pump 1500w', '2026-11-25 05:00'], [(int) $juan->listingId, $juan->listingTitle, $juan->lastMessageAt->copy()->timezone('Asia/Manila')->format('Y-m-d H:i')]);
        $this->assertSame('2026-11-11 10:00', $ana->fresh()->lastMessageAt->copy()->timezone('Asia/Manila')->format('Y-m-d H:i'));
        $list = $this->actingAs($admin)->getJson(route('fb-marketplace.inbox-data', ['show' => 'all']))->assertOk()->json('data.threads');
        $this->assertSame([$juan->id, $ana->id, $ben->id, $carlo->id], array_column($list, 'id'));
        // (2026-12-24: as an inbox shows it: today's time, else the day)
        $this->assertSame(['5:00 AM', 'Nov 11', 'Nov 11, 2026 10:00 AM'], [$list[0]['at'], $list[1]['at'], $list[1]['atFull']]);
        $one = $this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $juan->id]))->assertOk()->json('data');
        // until its read, the chat shows its last line as the inbox shows it, the item, and where its read is
        $this->assertSame(['Is this still available?', 'Solar water pump 1500w', true, 0, []], [$one['snippet'], $one['listing']['title'], $one['readState']['waiting'], $one['readState']['ahead'], $one['messages']]);
        $this->assertSame(3, $this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $carlo->id]))->json('data.readState.ahead'));

        // 2. each chat is read, the newest first; it says which listing it is about (the link at its top)
        $t2 = $this->nextLater()['task'];
        $this->assertSame(['mt-' . $juan->id, FbMarketplace::INBOX_URL, 'Juan Dela Cruz'], [$t2['id'], $t2['url'], $t2['open']['name']]);
        $this->report($t2['id'], true, ['url' => '', 'name' => 'Juan Dela Cruz', 'item' => ['id' => '111111', 'title' => 'Rice thresher'], 'top' => ['Juan Dela Cruz', 'Rice thresher', '₱15,000'],
            'seen' => ['where' => 'box', 'rows' => 3, 'blocks' => 4, 'list' => true],
            'messages' => [['from' => 'them', 'text' => 'Hi, is this still available?'], ['from' => 'me', 'text' => 'Yes po'], ['from' => 'them', 'text' => 'Is this still available?']]])->assertOk();
        $juan->refresh();
        $this->assertSame([$rice->id, 'Rice thresher', '111111', true, 3, null], [(int) $juan->listingId, $juan->listingTitle, $juan->context['itemId'], (bool) $juan->unanswered,
            FbmMessage::where('threadId', $juan->id)->count(), $juan->runStatus]);

        // 3. a chat whose messages could not be picked out of the page: its first lines name the item, the AI reads its words
        $t3 = $this->nextLater()['task'];
        $this->assertSame('mt-' . $ana->id, $t3['id']);
        $words = implode("\n", ['Ana Reyes', 'Rice thresher', '₱15,000 · Cabanatuan', 'Nov 11, 2026, 9:58 AM', 'Ana Reyes sent', 'Pwede meet up sa Cabanatuan?', 'You sent', 'Opo, sa SM po', 'Ana Reyes sent', 'Pwede meet up?', 'Aa']);
        $this->report($t3['id'], true, ['url' => 'https://www.facebook.com/messages/t/7001/', 'name' => 'Ana Reyes', 'messages' => [], 'text' => $words,
            'top' => ['Ana Reyes', 'Rice thresher', '₱15,000 · Cabanatuan'], 'seen' => ['where' => 'box', 'rows' => 0, 'blocks' => 9, 'list' => false]])->assertOk();
        $ana->refresh();
        $this->assertSame([$rice->id, 'Rice thresher', '7001', true], [(int) $ana->listingId, $ana->listingTitle, $ana->threadKey, is_array($ana->context['chatAi'] ?? null)]);
        $one = $this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $ana->id]))->json('data');
        $this->assertSame([true, false, 'Pwede meet up?', []], [$one['readState']['aiReading'], $one['readState']['waiting'], $one['snippet'], $one['messages']]);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->answer(['item' => 'Rice thresher', 'messages' => [
            ['from' => 'them', 'text' => 'Pwede meet up sa Cabanatuan?'], ['from' => 'me', 'text' => 'Opo, sa SM po'], ['from' => 'them', 'text' => 'Pwede meet up?'],
            ['from' => 'them', 'text' => 'Bibilhin ko na po'],   // (not in the words: never kept)
            ['from' => 'someone', 'text' => 'Aa'],
        ]])), '*' => Http::response('nope', 500)]);
        $this->assertSame(1, FbmImport::aiReads($this->now()));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.anthropic.com') && str_contains((string) json_encode($r->data()), 'Opo, sa SM po'));
        $ana->refresh();
        $this->assertSame([['Pwede meet up sa Cabanatuan?', 'in'], ['Opo, sa SM po', 'out'], ['Pwede meet up?', 'in']],
            FbmMessage::where('threadId', $ana->id)->orderBy('id')->get()->map(fn ($m) => [$m->body, $m->direction])->all());
        $this->assertSame([true, null, false], [(bool) $ana->unanswered, $ana->runStatus, isset($ana->context['chatAi'])]);   // (from before: kept, nothing answered)
        $this->assertTrue($this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $ana->id]))->json('data.readState.byAi'));

        // 4. a read that does not work says why; after the third it stops, until "Read it again"
        for ($i = 1; $i <= FbMarketplace::MAX_TRIES; $i++) {
            $t = $this->nextLater()['task'];
            $this->assertSame('mt-' . $ben->id, $t['id']);
            $this->report($t['id'], false, [], ['code' => 'page_not_loaded', 'message' => 'The chat with Ben Cruz did not open when its row was pressed.'])->assertOk();
        }
        $rs = $this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $ben->id]))->json('data.readState');
        $this->assertSame([false, true, 'The chat with Ben Cruz did not open when its row was pressed.'], [$rs['waiting'], $rs['gaveUp'], $rs['error']]);
        $this->actingAs($admin)->postJson(route('fb-marketplace.thread-action'), ['id' => $ben->id, 'action' => 'read'])->assertOk();
        $t = $this->nextLater()['task'];
        $this->assertSame('mt-' . $ben->id, $t['id']);
        $this->report($t['id'], true, ['messages' => [['from' => 'them', 'text' => 'Magkano?'], ['from' => 'me', 'text' => 'Sige po']]])->assertOk();
        $this->assertNull($ben->fresh()->context['readError'] ?? null);
        // a chat about none of your listings keeps the item Facebook named
        $t = $this->nextLater()['task'];
        $this->assertSame('mt-' . $carlo->id, $t['id']);
        $this->report($t['id'], true, ['top' => ['Carlo Dee', 'Old bike', '₱2,500'], 'messages' => [['from' => 'them', 'text' => 'Last price?']]])->assertOk();
        $this->assertSame([null, 'Old bike'], [$carlo->fresh()->listingId, $carlo->fresh()->listingTitle]);
        $this->assertNull($this->nextLater()['task']);
        $this->assertSame('done', FbmSetting::where('usersId', $this->uid())->value('importState'));

        // 5. the regular reads: a new chat that came after the last read is answered; one from before that read did not reach is read quietly
        $this->on();
        $this->travel(30)->minutes();
        $t4 = $this->next()['task'];
        $this->assertSame('mi-' . $this->uid(), $t4['id']);
        $this->report($t4['id'], true, ['source' => 'inbox', 'threads' => [
            ['key' => 'p-dina', 'url' => '', 'name' => 'Dina Lopez', 'title' => 'Rice thresher', 'snippet' => 'Available pa po?', 'unread' => true, 'role' => 'selling', 'when' => '2m', 'open' => ['name' => 'Dina Lopez', 'title' => 'Rice thresher']],
            // (opened by the read: no longer unread on Facebook, nothing new)
            ['key' => 'p-juan', 'url' => '', 'name' => 'Juan Dela Cruz', 'title' => '', 'snippet' => 'Is this still available?', 'unread' => false, 'role' => 'selling', 'when' => '6h', 'open' => ['name' => 'Juan Dela Cruz', 'title' => '']],
            ['key' => 'p-ed', 'url' => '', 'name' => 'Ed Santos', 'title' => 'Rice thresher', 'snippet' => 'Hello po', 'unread' => true, 'role' => 'selling', 'when' => '3d', 'open' => ['name' => 'Ed Santos', 'title' => 'Rice thresher']],
        ]])->assertOk();
        $dina = FbmThread::where('threadKey', 'p-dina')->first();
        $ed = FbmThread::where('threadKey', 'p-ed')->first();
        $this->assertSame([true, false], [(bool) $dina->needsRead, (bool) $dina->importRead]);
        $this->assertSame([true, true, true], [(bool) $ed->needsRead, (bool) $ed->importRead, (bool) $ed->context['before']]);
        $t5 = $this->nextLater()['task'];
        $this->assertSame('mt-' . $dina->id, $t5['id']);
        $this->report($t5['id'], true, ['messages' => [['from' => 'them', 'text' => 'Available pa po?']]])->assertOk();
        $this->assertSame(1, FbmMessage::where('threadId', $dina->id)->where('author', 'flow')->count());
        FbmMessage::where('threadId', $dina->id)->where('author', 'flow')->update(['status' => 'cancelled']);
        $t6 = $this->nextLater()['task'];
        $this->assertSame('mt-' . $ed->id, $t6['id']);
        $this->report($t6['id'], true, ['messages' => [['from' => 'them', 'text' => 'Hello po']]])->assertOk();
        $this->assertSame([true, null, 0], [(bool) $ed->fresh()->unanswered, $ed->fresh()->runStatus, FbmMessage::where('threadId', $ed->id)->where('author', 'flow')->count()]);

        // 6. every import reads the inbox again for 1.14.1, and every chat with no message read is read again
        $none = $this->thread(['threadKey' => 'p-none', 'threadUrl' => '', 'buyerName' => 'No Message', 'needsRead' => false, 'readTries' => 3, 'readAt' => $this->now()]);
        (require base_path('database/migrations/2026_12_23_980000_fb_marketplace_chats_read_again.php'))->up();
        $row = FbmSetting::where('usersId', $this->uid())->first();
        $this->assertSame(['inbox', null], [$row->importState, $row->inboxReadAt]);
        $this->assertSame([true, true, 0], [(bool) $none->fresh()->needsRead, (bool) $none->fresh()->importRead, (int) $none->fresh()->readTries]);
        $this->assertFalse((bool) $ana->fresh()->needsRead);   // (its messages are in)
        $this->assertStringContainsString('Sharer extension 1.14.1', (string) FbmLog::where('usersId', $this->uid())->latest('id')->value('message'));

        // Facebook's other times
        $at = Carbon::parse(self::NOW, 'Asia/Manila');
        $this->assertSame(['2025-12-05', '2025-12-05', '2026-11-03'], [FbmImport::when('12/5/25', $at)->format('Y-m-d'), FbmImport::when('12/5', $at)->format('Y-m-d'), FbmImport::when('11/3', $at)->format('Y-m-d')]);
        $this->assertSame(['2026-11-25 00:00', '2026-11-24 23:59', '2026-11-25 08:00', '2026-11-25 09:56'],
            [FbmImport::whenLatest('Yesterday', $at)->format('Y-m-d H:i'), FbmImport::whenLatest('Tue', $at)->format('Y-m-d H:i'), FbmImport::whenLatest('2h', $at)->format('Y-m-d H:i'), FbmImport::whenLatest('5m', $at)->format('Y-m-d H:i')]);
        $this->assertNull(FbmImport::whenLatest('', $at));
    }

    public function test_facebooks_own_lines_for_each_message_days_written_day_first_and_the_inbox_sorted_and_filtered(): void
    {
        // 2026-12-24, the user: "looks like not chats are get and not arranged in a good way. i cannot even filter it in the marketplace manager
        // inbox". The live chats were Facebook's screen-reader lines, all "yours"; its days are written day first. (Made-up names, Facebook's own shapes.)
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $pump = $this->listing(['title' => 'Solar water pump 1500w with panel and controller', 'status' => 'listed', 'fbListingId' => '333333']);
        $rice = $this->listing(['status' => 'listed', 'fbListingId' => '111111']);
        $junk = $this->listing(['title' => '· Listed on 20/11/2025', 'status' => 'listed']);
        $now = $this->now();   // Wednesday 25 Nov 2026, 10:00

        // 1. the lines: who wrote each one and when, Facebook's own left out
        $read = [
            ['from' => 'me', 'text' => 'Enter, Conversation details'],
            ['from' => 'me', 'text' => 'Enter, Message sent 9 November 2026, 04:27 by Lito: Is this still available?'],
            ['from' => 'me', 'text' => 'Enter, Message sent 9 November 2026, 04:27 by Lito: One rich content attachment attached'],
            ['from' => 'me', 'text' => 'Enter, Message sent Monday 20:59 by You: Yes, are you interested?'],
            ['from' => 'me', 'text' => 'Enter, Message sent Monday 20:59 by You: To help identify and reduce scams and fraud, Meta may use technology to review Marketplace messages.'],
            ['from' => 'me', 'text' => 'Sent 7h ago'],
            ['from' => 'them', 'text' => 'Send a quick response'],
            ['from' => 'them', 'text' => 'Yes. Are you interested?'],
            ['from' => 'me', 'text' => 'Enter, Message sent 22:26 by Lito: Magkano po last price?'],
            ['from' => 'me', 'text' => 'Enter, Message sent 22:26 by Lito: Lito is waiting for your response.'],
        ];
        $lines = FbmChatLines::normalize($read, $now, 'dmy');
        $this->assertSame([['them', 'Is this still available?', '2026-11-09 04:27'], ['me', 'Yes, are you interested?', '2026-11-23 20:59'], ['them', 'Magkano po last price?', '2026-11-24 22:26']],
            array_map(fn ($l) => [$l['from'], $l['text'], $l['at']->format('Y-m-d H:i')], $lines));
        $this->assertSame('Lito', FbmChatLines::buyerOf($lines));
        // (1.14.2 sends them already split: the same)
        $this->assertSame('them', FbmChatLines::normalize([['from' => 'them', 'text' => 'Magkano?', 'at' => '22:26', 'by' => 'Lito']], $now)[0]['from']);
        $this->assertSame(['me', '2026-11-24 22:26'], [FbmChatLines::normalize([['from' => 'them', 'text' => 'Sige', 'at' => '22:26', 'by' => 'You']], $now)[0]['from'], FbmChatLines::normalize([['text' => 'Sige', 'at' => '22:26', 'by' => 'You']], $now)[0]['at']->format('Y-m-d H:i')]);
        // the days: which way round comes from what the pages show
        $this->assertSame([null, 'dmy', 'dmy', 'mdy', 'dmy'], [FbmImport::orderFrom(['12/12/2025']), FbmImport::orderFrom(['19/11/2025']), FbmImport::orderFrom(['7 Dec']), FbmImport::orderFrom(['Dec 7']),
            FbmImport::orderFrom(FbmChatLines::whens($read))]);
        $this->assertSame(['2025-12-11', '2025-11-12', '2025-12-07', '2026-11-24 08:15', '2025-12-09 04:27', '2026-11-25 09:30'], [
            FbmImport::when('11/12/2025', $now, 'dmy')->format('Y-m-d'), FbmImport::when('11/12/2025', $now)->format('Y-m-d'), FbmImport::when('7 Dec', $now)->format('Y-m-d'),
            FbmImport::messageTime('Yesterday 08:15', $now)->format('Y-m-d H:i'), FbmImport::messageTime('December 9, 2025 at 4:27 AM', $now)->format('Y-m-d H:i'),
            FbmImport::messageTime('Today at 9:30', $now)->format('Y-m-d H:i')]);
        $this->assertNull(FbmImport::messageTime('Today at 11:30', $now), 'never later than now');
        $this->assertSame([true, true, false], [FbmImport::notTitle('· Listed on 20/11/2025'), FbmImport::notTitle('20/11/2025'), FbmImport::notTitle('Rice thresher')]);

        // 2. a chat read: who wrote each message and when (Facebook's time), its last one the buyer's: it waits for an answer
        $t = $this->thread(['buyerName' => 'Lito Cruz', 'listingTitle' => $pump->title, 'listingId' => $pump->id, 'importedAt' => $now, 'needsRead' => true, 'importRead' => true]);
        $task = $this->next()['task'];
        $this->assertSame('mt-' . $t->id, $task['id']);
        $this->report($task['id'], true, ['name' => 'Lito Cruz', 'messages' => $read])->assertOk();
        $t->refresh();
        $this->assertSame([['in', 'Is this still available?', null, '2026-11-09 04:27'], ['out', 'Yes, are you interested?', 'facebook', '2026-11-23 20:59'], ['in', 'Magkano po last price?', null, '2026-11-24 22:26']],
            FbmMessage::where('threadId', $t->id)->orderBy('id')->get()->map(fn ($m) => [$m->direction, $m->body, $m->author, $m->facebookAt->format('Y-m-d H:i')])->all());
        $this->assertSame(['them', true, '2026-11-24 22:26', 'dmy'], [$t->lastFrom, (bool) $t->unanswered, $t->lastMessageAt->copy()->timezone('Asia/Manila')->format('Y-m-d H:i'),
            FbMarketplace::row($this->uid())->values['dateOrder'] ?? null]);

        // 3. the inbox: days read day first, a row with no buyer's name (read one place up before) put right, unread here until opened
        $task = $this->nextLater()['task'];
        $this->assertSame('mi-' . $this->uid(), $task['id']);
        $this->report($task['id'], true, ['source' => 'inbox', 'threads' => [
            ['key' => 'p-ana', 'url' => '', 'name' => 'Ana Reyes', 'title' => 'Old bike', 'snippet' => 'Available pa?', 'unread' => true, 'role' => 'selling', 'when' => '11/12/2025', 'open' => ['name' => 'Ana Reyes', 'title' => 'Old bike']],
            ['key' => 'p-up', 'url' => '', 'name' => $pump->title, 'title' => 'Wala pa po', 'snippet' => '7 Dec', 'unread' => false, 'role' => 'selling', 'when' => '', 'open' => ['name' => $pump->title, 'title' => '']],
        ]])->assertOk();
        $ana = FbmThread::where('threadKey', 'p-ana')->first();
        $up = FbmThread::where('threadKey', 'p-up')->first();
        $this->assertSame(['2025-12-11', true], [$ana->lastMessageAt->copy()->timezone('Asia/Manila')->format('Y-m-d'), (bool) $ana->unseen]);
        $this->assertSame([null, $pump->title, $pump->id, 'Wala pa po', '2025-12-07', '7 Dec'], [$up->buyerName, $up->listingTitle, (int) $up->listingId, $up->snippet,
            $up->lastMessageAt->copy()->timezone('Asia/Manila')->format('Y-m-d'), $up->context['when']]);

        // 4. the list: newest first by Facebook's time, the last message read, as an inbox shows the time; filters and the order
        $list = fn (array $q) => $this->actingAs($admin)->getJson(route('fb-marketplace.inbox-data', $q + ['show' => 'all']))->assertOk()->json('data');
        $d = $list([]);
        $this->assertSame([$t->id, $ana->id, $up->id], array_column($d['threads'], 'id'));
        $this->assertSame(['Magkano po last price?', 'Yesterday', 'them'], [$d['threads'][0]['last'], $d['threads'][0]['at'], $d['threads'][0]['lastFrom']]);
        $this->assertSame(['Dec 11, 2025', true], [$d['threads'][1]['at'], $d['threads'][1]['unseen']]);
        $this->assertSame([1, 1], [$d['counts']['unread'], $d['counts']['wrote']]);
        $this->assertSame([[$pump->id, 2]], array_map(fn ($i) => [$i['id'], $i['n']], $d['items']));
        $this->assertSame(1, $d['noItem']);
        $this->assertSame([$up->id, $ana->id, $t->id], array_column($list(['sort' => 'old'])['threads'], 'id'));
        $this->assertSame([$t->id], array_column($list(['wrote' => 1])['threads'], 'id'));
        $this->assertSame([$ana->id], array_column($list(['unread' => 1])['threads'], 'id'));
        $this->assertSame([$t->id, $up->id], array_column($list(['item' => $pump->id])['threads'], 'id'));
        $this->assertSame([$ana->id], array_column($list(['item' => 'none'])['threads'], 'id'));
        $this->assertSame([$t->id], array_column($list(['q' => 'last price'])['threads'], 'id'), 'the messages are searched too');
        // opened here: no longer unread; each message with Facebook's time
        $one = $this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $t->id]))->assertOk()->json('data');
        $this->assertSame(['Nov 9, 4:27 AM', 'Nov 23, 8:59 PM'], [$one['messages'][0]['at'], $one['messages'][1]['at']]);
        $this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $ana->id]))->assertOk();
        $this->assertSame(0, $list([])['counts']['unread']);
        $this->actingAs($admin)->get(route('fb-marketplace.inbox'))->assertOk()->assertSee('Buyer wrote last')->assertSee('Newest first');

        // 5. what 1.14.1 kept, put right once (2026_12_24_100000): the messages from Facebook's lines, a row read one place up, Facebook's "Listed on" line
        $old = $this->thread(['buyerName' => 'Mara', 'listingTitle' => 'Rice thresher', 'importedAt' => $now, 'readAt' => $now, 'lastMessageAt' => Carbon::parse('2025-12-12 12:00', 'Asia/Manila')]);
        $shifted = $this->thread(['threadKey' => 'p-shifted', 'threadUrl' => '', 'buyerName' => 'Rice thresher', 'listingTitle' => 'Wala pa po', 'snippet' => '7 Dec', 'importedAt' => $now, 'readAt' => $now]);
        $kept = fn ($t, $dir, $body, $author = 'facebook') => FbmMessage::create(['usersId' => $this->uid(), 'threadId' => $t->id, 'direction' => $dir, 'body' => $body,
            'fingerprint' => FbMarketplace::fingerprint($dir, $body), 'status' => $dir === 'in' ? 'read' : 'sent', 'author' => $dir === 'in' ? null : $author, 'imported' => true, 'delete_status' => 'active']);
        $kept($old, 'out', 'Enter, Message sent 18 December 2025, 16:02 by Mara: Available pa po?');
        $kept($old, 'out', 'Enter, Message sent 18 December 2025, 16:05 by You: Yes po');
        $kept($old, 'in', 'Yes. Are you interested?');
        $kept($old, 'out', 'Enter, Message sent 19 December 2025, 09:00 by Mara: Magkano?');
        $kept($shifted, 'out', 'Enter, Message sent 7 December 2025, 10:00 by Nilo: Wala pa po');
        $row = FbMarketplace::row($this->uid());
        $row->values = array_diff_key((array) $row->values, ['dateOrder' => 1]);
        $row->save();
        $before = FbmMessage::where('threadId', $t->id)->where('delete_status', 'active')->pluck('id')->all();
        (require base_path('database/migrations/2026_12_24_100000_fb_marketplace_chats_sorted.php'))->up();
        $old->refresh();
        $this->assertSame([['in', 'Available pa po?', '2025-12-18 16:02'], ['out', 'Yes po', '2025-12-18 16:05'], ['in', 'Magkano?', '2025-12-19 09:00']],
            FbmMessage::where('threadId', $old->id)->where('delete_status', 'active')->orderBy('id')->get()->map(fn ($m) => [$m->direction, $m->body, $m->facebookAt->format('Y-m-d H:i')])->all());
        $this->assertSame(['them', true, '2025-12-19 09:00'], [$old->lastFrom, (bool) $old->unanswered, $old->lastMessageAt->copy()->timezone('Asia/Manila')->format('Y-m-d H:i')]);
        $shifted->refresh();
        $this->assertSame(['Nilo', 'Rice thresher', $rice->id, 'Wala pa po'], [$shifted->buyerName, $shifted->listingTitle, (int) $shifted->listingId, $shifted->snippet]);
        $this->assertSame('deleted', $junk->fresh()->delete_status);
        $this->assertSame('dmy', FbMarketplace::row($this->uid())->fresh()->values['dateOrder'] ?? null);
        $this->assertSame($before, FbmMessage::where('threadId', $t->id)->where('delete_status', 'active')->pluck('id')->all(), 'a chat read the new way is left as it is');
        $this->assertStringContainsString('put in order', (string) FbmLog::where('usersId', $this->uid())->latest('id')->value('message'));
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
        $pump = $this->listing(['title' => 'Water pump', 'status' => 'listed']);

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

        // flows (2026-12-24: each listing its own): a listing with its flow gets no second one, one without gets it (off)
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-create'), ['template' => 'handover'])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-create'), ['listingId' => $flow->listingId, 'template' => 'handover'])
            ->assertStatus(422)->assertJsonPath('data.url', route('fb-marketplace.flow', ['id' => $flow->id]));
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-create'), ['listingId' => $pump->id, 'copyFrom' => $flow->id])->assertOk();
        $pumpFlow = FbmFlow::active()->where('listingId', $pump->id)->first();
        $this->assertSame([false, FbmGraph::from($flow->graph)->toJson()], [(bool) $pumpFlow->isOn, $pumpFlow->graph]);
        $this->actingAs($admin)->get(route('fb-marketplace.flows', ['listing' => $pump->id]))->assertOk();
        $list = $this->actingAs($admin)->getJson(route('fb-marketplace.flows-data'))->assertOk()->json('data');
        $this->assertSame([$flow->id, $pumpFlow->id], collect($list['listings'])->sortBy('id')->pluck('flow.id')->values()->all());
        $this->assertSame([], $list['loose']);
        // copied to a listing that has a flow: kept, unless "Replace their flow"
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-copy'), ['id' => $flow->id, 'listingIds' => [$pump->id]])->assertOk()->assertJsonPath('data.made', 0);
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-copy'), ['id' => $flow->id, 'listingIds' => [$pump->id], 'replace' => 1, 'on' => 1])->assertOk()->assertJsonPath('data.made', 1);
        $this->assertSame('deleted', $pumpFlow->fresh()->delete_status);
        $copy = FbMarketplace::flowOf($pump->fresh());
        $this->assertSame([true, $pump->id], [(bool) $copy->isOn, (int) $copy->listingId]);
        // a flow from before (no listing) cannot be switched on until it is given one that has none
        $loose = FbmFlow::create(['usersId' => $this->uid(), 'name' => 'New reply flow', 'graph' => $flow->graph, 'isOn' => false, 'isDefault' => true, 'delete_status' => 'active']);
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-switch'), ['id' => $loose->id, 'on' => 1])->assertStatus(422);
        $this->assertSame('New reply flow', $this->actingAs($admin)->getJson(route('fb-marketplace.flows-data'))->json('data.loose.0.name'));
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-attach'), ['id' => $loose->id, 'listingId' => $pump->id])->assertStatus(422);
        $bike = $this->listing(['title' => 'Bike', 'status' => 'listed']);
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-attach'), ['id' => $loose->id, 'listingId' => $bike->id])->assertOk();
        $this->assertSame([$bike->id, false], [(int) $loose->fresh()->listingId, (bool) $loose->fresh()->isDefault]);
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-switch'), ['id' => $loose->id, 'on' => 1])->assertOk();
        // a broken one is saved switched off, and cannot be switched on; deleted
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-save'), ['id' => $flow->id, 'name' => 'Broken',
            'graph' => json_encode(['version' => 1, 'steps' => [['id' => 's', 'kind' => 'start', 'data' => []], ['id' => 'x', 'kind' => 'decide', 'data' => ['branches' => []]]]])])
            ->assertOk()->assertJsonPath('data.flow.on', false);
        $this->assertFalse((bool) $flow->fresh()->isOn);
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-switch'), ['id' => $flow->id, 'on' => 1])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-delete'), ['id' => $flow->id])->assertOk();
        $this->assertSame('deleted', $flow->fresh()->delete_status);
        $this->actingAs($admin)->postJson(route('fb-marketplace.flow-copy'), ['id' => $flow->id, 'listingIds' => [$bike->id]])->assertStatus(404);

        // another admin sees none of it
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->getJson(route('fb-marketplace.thread', ['id' => $t->id]))->assertStatus(404);
        $this->actingAs($other)->postJson(route('fb-marketplace.thread-action'), ['id' => $t->id, 'action' => 'close'])->assertStatus(404);

        // settings: the hours must make sense
        $this->actingAs($admin)->postJson(route('fb-marketplace.settings-save'), ['dayStart' => 20, 'dayEnd' => 8])->assertStatus(422);
    }

    // ---------------- 2026-12-24: per listing, not needed, held chats, inventory, upkeep (Sharer 1.15.0) ----------------

    /** A listing's own flow, of the steps given (after its start). */
    private function flowOf(FbmListing $l, array $steps, string $name = 'Its flow'): FbmFlow
    {
        return FbmFlow::create(['usersId' => $this->uid(), 'name' => $name, 'graph' => json_encode(['version' => 1, 'steps' => array_merge([['id' => 's', 'kind' => 'start', 'data' => []]], $steps)]),
            'isOn' => true, 'isDefault' => false, 'listingId' => $l->id, 'delete_status' => 'active']);
    }

    /** The ids of the chats the Inbox lists. */
    private function threadIds(array $query = []): array
    {
        return collect($this->actingAs($this->admin())->getJson(route('fb-marketplace.inbox-data', $query))->assertOk()->json('data.threads'))->pluck('id')->all();
    }

    private function newAgent(): StudioShareSetting
    {
        return StudioShareSetting::for($this->uid())->forceFill(['agentVersion' => '1.15.0']);
    }

    private function at(string $key): Carbon
    {
        return Carbon::parse(FbMarketplace::row($this->uid())->values[$key], 'Asia/Manila');
    }

    public function test_a_listing_not_needed_is_hidden_never_read_again_and_no_flow_answers_its_chats(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $this->simpleFlow();
        $l = $this->sold();
        $l->forceFill(['fbListingId' => '5550001', 'importedAt' => $this->now(), 'cardAction' => 'renew'])->save();
        $pump = $this->listing(['title' => 'Water pump', 'status' => 'listed', 'listedAt' => $this->now()->subDay(), 'fbListingId' => '5550002']);

        // each listing its own flow: the rice thresher's answers its chats; the pump has none, nor a chat about no listing
        $t = $this->thread(['listingId' => $l->id]);
        $this->assertSame($l->id, (int) FbMarketplace::flowFor($t)->listingId);
        $this->assertNull(FbMarketplace::flowFor($this->thread(['listingId' => $pump->id, 'buyerName' => 'Ana Cruz', 'listingTitle' => 'Water pump'])));
        $this->assertNull(FbMarketplace::flowFor($this->thread(['listingId' => null, 'buyerName' => 'Ben Ramos'])));
        FbmEngine::start($t, $this->now());
        $this->assertSame('waiting', $t->fresh()->runStatus);
        $queued = FbmMessage::where('threadId', $t->id)->where('status', 'queued')->first();
        $this->assertNotNull($queued);
        $this->assertContains($t->id, $this->threadIds(['show' => 'all']));

        // set as not needed: its chats leave their flow, nothing of it goes, nothing is pressed for it
        $this->actingAs($admin)->postJson(route('fb-marketplace.listing-action'), ['id' => $l->id, 'action' => 'notneeded'])->assertOk()->assertJsonPath('data.listing.notNeeded', true);
        $t->refresh();
        $l->refresh();
        $this->assertSame(['stopped', null], [$t->runStatus, $l->cardAction]);
        $this->assertSame('cancelled', $queued->fresh()->status);
        $this->assertNull(FbMarketplace::flowFor($t));
        FbmEngine::buyerWrote($t, $this->now());
        $this->assertSame('stopped', $t->fresh()->runStatus);
        // hidden from the listings, the inbox and its counts; Listings > Not needed shows it
        $ids = collect($this->actingAs($admin)->getJson(route('fb-marketplace.listings-data'))->json('data.listings'))->pluck('id')->all();
        $this->assertNotContains($l->id, $ids);
        $this->assertContains($pump->id, $ids);
        $this->assertSame([$l->id], collect($this->actingAs($admin)->getJson(route('fb-marketplace.listings-data', ['show' => 'not_needed']))->json('data.listings'))->pluck('id')->all());
        $this->assertNotContains($t->id, $this->threadIds(['show' => 'all']));
        // never read from Facebook again: Your listings' read leaves it as it is, and does not bring it in again by its title
        FbmImport::reportMine($this->uid(), true, '', '', ['source' => 'selling', 'listings' => [
            ['id' => '5550001', 'title' => 'Rice thresher (new words)', 'price' => 'PHP9,000', 'status' => 'Sold'],
            ['id' => '', 'title' => 'Rice thresher', 'price' => 'PHP15,000', 'status' => 'Active'],
        ]], $this->now());
        $l->refresh();
        $this->assertSame(['Rice thresher', 15000.0, 'listed'], [$l->title, (float) $l->price, $l->status]);
        $this->assertSame(1, FbmListing::active()->where('title', 'like', 'Rice thresher%')->count());

        // needed again: back, and its flow answers again
        $this->actingAs($admin)->postJson(route('fb-marketplace.listing-action'), ['id' => $l->id, 'action' => 'needed'])->assertOk();
        $this->assertNotNull(FbMarketplace::flowFor($t->fresh()));
        $this->assertContains($t->id, $this->threadIds(['show' => 'all']));
    }

    public function test_a_listings_chats_stay_with_the_ai_until_its_flow_shows_them(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $l = $this->sold();
        $l->forceFill(['inboxAfterFlow' => true])->save();
        $this->flowOf($l, [
            ['id' => 'a', 'kind' => 'send', 'data' => ['text' => 'Hi {buyer_first_name|there}! Ilan po kukunin ninyo?']],
            ['id' => 'w', 'kind' => 'wait_reply', 'data' => ['amount' => 1, 'unit' => 'days'], 'branches' => [
                ['key' => 'replied', 'label' => 'Replied', 'steps' => [['id' => 'i', 'kind' => 'inbox', 'data' => ['note' => 'They answered']]]],
                ['key' => 'no_reply', 'label' => 'No reply', 'steps' => [['id' => 'e', 'kind' => 'end', 'data' => []]]],
            ]],
        ]);
        $t = $this->thread(['listingId' => $l->id]);
        FbmEngine::start($t, $this->now());
        $t->refresh();
        // with the AI for now: not in the Inbox, only under "Show them"
        $this->assertTrue(FbMarketplace::isHeld($t));
        $this->assertNotContains($t->id, $this->threadIds());
        $this->assertNotContains($t->id, $this->threadIds(['show' => 'all']));
        $this->assertContains($t->id, $this->threadIds(['held' => 1]));
        $this->assertSame(1, $this->actingAs($admin)->getJson(route('fb-marketplace.inbox-data'))->json('data.counts.held'));

        // the buyer answers: the flow's "Show in my inbox"
        FbmMessage::where('threadId', $t->id)->update(['status' => 'sent']);
        FbmEngine::buyerWrote($t, $this->now()->addMinutes(5));
        $t->refresh();
        $this->assertNotNull($t->shownAt);
        $this->assertTrue((bool) $t->unseen);
        $this->assertFalse(FbMarketplace::isHeld($t));
        $this->assertContains($t->id, $this->threadIds());

        // "Show it in my Inbox now", by hand; a hand-over shows a chat too
        $t2 = $this->thread(['listingId' => $l->id, 'buyerName' => 'Ana Cruz']);
        FbmEngine::start($t2, $this->now());
        $this->assertTrue(FbMarketplace::isHeld($t2->fresh()));
        $this->actingAs($admin)->postJson(route('fb-marketplace.thread-action'), ['id' => $t2->id, 'action' => 'show'])->assertOk();
        $this->assertFalse(FbMarketplace::isHeld($t2->fresh()));
        $this->assertContains($t2->id, $this->threadIds());
        $t3 = $this->thread(['listingId' => $l->id, 'buyerName' => 'Ben Ramos']);
        FbmEngine::start($t3, $this->now());
        FbmEngine::handoff($t3->fresh(), 'Wants to buy two.', $this->now());
        $this->assertFalse(FbMarketplace::isHeld($t3->fresh()));
        $this->assertContains($t3->id, $this->threadIds());
        // without the setting its chats show from the start
        $l->forceFill(['inboxAfterFlow' => false])->save();
        $t4 = $this->thread(['listingId' => $l->id, 'buyerName' => 'Cora Diaz']);
        FbmEngine::start($t4, $this->now());
        $this->assertContains($t4->id, $this->threadIds());
    }

    public function test_the_inventory_sells_out_keeps_facebook_in_step_and_the_flow_reads_it(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $l = $this->sold();
        $l->forceFill(['fbListingId' => '5550001'])->save();
        $save = fn (array $over = []) => $this->actingAs($admin)->postJson(route('fb-marketplace.listing-save'), array_merge(['id' => $l->id, 'title' => 'Rice thresher', 'price' => 15000,
            'category' => 'Tools', 'condition' => 'used_good', 'stock' => 2, 'soldCount' => 0, 'fbSync' => 1], $over));
        $save()->assertOk();
        $l->refresh();
        $this->assertSame([2, 0, 2, true, 'listed'], [$l->stock, (int) $l->soldCount, $l->left(), (bool) $l->fbSync, $l->status]);

        // "If 1 or fewer are left": Yes / No, and {stock_left} in the words
        $this->flowOf($l, [['id' => 'c', 'kind' => 'check', 'data' => ['cond' => 'left_atmost', 'n' => 1], 'branches' => [
            ['key' => 'yes', 'steps' => [['id' => 'y', 'kind' => 'send', 'data' => ['text' => 'Last one na po! {stock_left} left.']]]],
            ['key' => 'no', 'steps' => [['id' => 'n', 'kind' => 'send', 'data' => ['text' => 'Marami pa po: {stock_left} pa.']]]],
        ]]]);
        $t = $this->thread(['listingId' => $l->id]);
        FbmEngine::start($t, $this->now());
        $this->assertSame('Marami pa po: 2 pa.', FbmMessage::where('threadId', $t->id)->value('body'));

        // one sold (Listings > "Sold one"): 1 left
        $this->actingAs($admin)->postJson(route('fb-marketplace.listing-action'), ['id' => $l->id, 'action' => 'soldone'])->assertOk();
        $this->assertSame(1, $l->fresh()->left());
        $t2 = $this->thread(['listingId' => $l->id, 'buyerName' => 'Ana Cruz']);
        FbmEngine::start($t2, $this->now());
        $this->assertSame('Last one na po! 1 left.', FbmMessage::where('threadId', $t2->id)->value('body'));

        // the last one: sold here, and marked sold on Facebook at the extension's next step
        $res = $this->actingAs($admin)->postJson(route('fb-marketplace.listing-action'), ['id' => $l->id, 'action' => 'soldone'])->assertOk();
        $this->assertStringContainsString('None left', (string) $res->json('message'));
        $l->refresh();
        $this->assertSame(['sold', 'sold', 0], [$l->status, $l->cardAction, $l->left()]);
        $this->actingAs($admin)->postJson(route('fb-marketplace.listing-action'), ['id' => $l->id, 'action' => 'soldone'])->assertStatus(422);
        $this->assertTrue(FbmEngine::holds(['cond' => 'none_left'], $l));
        $this->assertTrue(FbmEngine::holds(['cond' => 'sold'], $l));
        $this->assertFalse(FbmEngine::holds(['cond' => 'left_atleast', 'n' => 1], $l));

        // an older extension is told to download 1.15.0 for it
        $old = StudioShareSetting::for($this->uid())->forceFill(['agentVersion' => '1.14.2']);
        $this->assertStringContainsString('1.15.0', (string) FbmUpkeep::cardTask($old, $this->uid(), FbMarketplace::settings($this->uid()), FbMarketplace::row($this->uid()), $this->now())['message']);

        // Sharer 1.15.0 presses "Mark as sold" on Your listings
        FbmMessage::query()->update(['status' => 'sent']);
        $this->version = '1.15.0';
        $inbox = $this->next()['task'];
        $this->assertSame('mp_inbox', $inbox['type']);
        $this->report($inbox['id'], true, ['threads' => []])->assertOk();
        $task = $this->nextLater()['task'];
        $this->assertSame(['mc-' . $this->uid(), 'mp_card', FbmImport::MINE_URL], [$task['id'], $task['type'], $task['url']]);
        $this->assertSame([['id' => $l->id, 'action' => 'sold', 'fbId' => '5550001', 'title' => 'Rice thresher', 'price' => '₱15,000']], $task['items']);
        $this->report($task['id'], true, ['items' => [['id' => $l->id, 'state' => 'done', 'said' => '']]])->assertOk();
        $l->refresh();
        $this->assertSame([null, 'Sold', null], [$l->cardAction, $l->fbStatus, $l->cardStepAt]);

        // stock again: on sale here, and available on Facebook next
        $save(['stock' => 5, 'soldCount' => 2])->assertOk();
        $l->refresh();
        $this->assertSame(['listed', 'available', 3], [$l->status, $l->cardAction, $l->left()]);
        // without "Keep Facebook in step" nothing is pressed on Facebook
        $l->forceFill(['cardAction' => null])->save();
        $save(['stock' => 2, 'soldCount' => 2, 'fbSync' => 0])->assertOk();
        $l->refresh();
        $this->assertSame(['sold', null], [$l->status, $l->cardAction]);
    }

    public function test_expired_listings_are_renewed_at_random_times_where_facebook_offers_it(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $uid = $this->uid();
        $ss = $this->newAgent();
        $c = FbMarketplace::settings($uid);
        $a = $this->listing(['title' => 'Rice thresher', 'status' => 'listed', 'listedAt' => $this->now()->subDays(10), 'fbListingId' => '5550001', 'importedAt' => $this->now()->subDays(10)]);
        $b = $this->listing(['title' => 'Water pump', 'status' => 'listed', 'fbListingId' => '5550002', 'importedAt' => $this->now()->subDays(10)]);
        $none = $this->listing(['title' => 'Bike', 'status' => 'listed', 'fbListingId' => '5550003', 'importedAt' => $this->now(), 'stock' => 1, 'soldCount' => 1]);
        $draft = $this->listing(['title' => 'Old fan']);

        // the first look: in 1 to 3 days, at a random minute in the hours
        $this->assertNull(FbmUpkeep::cardTask($ss, $uid, $c, FbMarketplace::row($uid), $this->now())['task']);
        $first = $this->at('nextRenewAt');
        $this->assertTrue($first->gt($this->now()) && $first->lte($this->now()->addDays(3)->endOfDay()), (string) $first);
        $this->assertTrue(FbMarketplace::inHours($c, $first));

        // the day's read finds the water pump expired: the look comes in 15 to 90 minutes
        FbmImport::reportMine($uid, true, '', '', ['source' => 'selling', 'listings' => [
            ['id' => '5550001', 'title' => 'Rice thresher', 'price' => 'PHP15,000', 'status' => 'Active'],
            ['id' => '5550002', 'title' => 'Water pump', 'price' => 'PHP15,000', 'status' => 'Active', 'expired' => true],
        ]], $this->now());
        $this->assertSame([false, true], [(bool) $a->fresh()->fbExpired, (bool) $b->fresh()->fbExpired]);
        $soon = $this->at('nextRenewAt');
        $this->assertTrue($soon->gte($this->now()->addMinutes(15)) && $soon->lte($this->now()->addMinutes(90)), (string) $soon);

        // then every listed listing on Facebook is looked at (not one with none left, not a draft), and the next look planned
        $this->travel(91)->minutes();
        $task = FbmUpkeep::cardTask($ss, $uid, $c, FbMarketplace::row($uid), $this->now())['task'];
        $this->assertSame(['mc-' . $uid, 'mp_card'], [$task['id'], $task['type']]);
        $this->assertSame([[$a->id, 'renew', '5550001'], [$b->id, 'renew', '5550002']], array_map(fn ($i) => [$i['id'], $i['action'], $i['fbId']], $task['items']));
        $this->assertNull($none->fresh()->cardAction);
        $this->assertNull($draft->fresh()->cardAction);
        $again = $this->at('nextRenewAt');
        $this->assertTrue($again->gte($this->now()->addDays(2)->startOfDay()) && $again->lte($this->now()->addDays(4)->endOfDay()), (string) $again);
        // a step going holds the others
        $this->assertNull(FbmUpkeep::cardTask($ss, $uid, $c, FbMarketplace::row($uid), $this->now())['task']);

        // Facebook offered Renew only on the water pump
        FbmUpkeep::reportCard($uid, true, '', '', ['items' => [['id' => $a->id, 'state' => 'not_offered', 'said' => 'Facebook offers no Renew for it now.'], ['id' => $b->id, 'state' => 'done']]], $this->now());
        $a->refresh();
        $b->refresh();
        $this->assertSame([null, false, null], [$a->cardAction, (bool) $a->fbExpired, $a->renewedAt]);
        $this->assertSame([null, false, 'Active'], [$b->cardAction, (bool) $b->fbExpired, $b->fbStatus]);
        $this->assertNotNull($b->renewedAt);

        // a press that did not take is tried again, 3 times in all; then it is left for you, said so
        $a->forceFill(['cardAction' => 'sold'])->save();
        foreach ([1, 2, 3] as $n) {
            $this->travel(1)->minutes();
            $t = FbmUpkeep::cardTask($ss, $uid, $c, FbMarketplace::row($uid), $this->now())['task'];
            $this->assertSame([[$a->id, 'sold']], array_map(fn ($i) => [$i['id'], $i['action']], $t['items']));
            FbmUpkeep::reportCard($uid, true, '', '', ['items' => [['id' => $a->id, 'state' => 'unsure', 'said' => 'The card still shows "Mark as sold".']]], $this->now());
            $this->assertSame($n, (int) $a->fresh()->cardTries);
        }
        $this->assertNull($a->fresh()->cardAction);
        $this->assertStringContainsString('could not be marked sold', (string) FbmLog::where('usersId', $uid)->orderByDesc('id')->value('message'));

        // Listings > "Renew on Facebook", and Settings > "Renew now"
        $this->actingAs($admin)->postJson(route('fb-marketplace.listing-action'), ['id' => $a->id, 'action' => 'renew'])->assertOk();
        $this->assertSame('renew', $a->fresh()->cardAction);
        $this->actingAs($admin)->postJson(route('fb-marketplace.listing-action'), ['id' => $draft->id, 'action' => 'renew'])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('fb-marketplace.upkeep'), ['action' => 'renew'])->assertOk();
        $this->assertTrue($this->at('nextRenewAt')->lte($this->now()->addMinutes(4)));
        // switched off in Settings: no look is planned
        FbMarketplace::saveSettings($uid, ['renew' => false]);
        $a->forceFill(['cardAction' => null])->save();
        $this->travel(10)->minutes();
        $this->assertNull(FbmUpkeep::cardTask($ss, $uid, FbMarketplace::settings($uid), FbMarketplace::row($uid), $this->now())['task']);
        $this->assertNull($a->fresh()->cardAction);
    }

    public function test_a_buyers_profile_is_found_in_the_chat_and_read_once(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $this->version = '1.15.0';
        $l = $this->sold();
        $t = $this->thread(['listingId' => $l->id, 'needsRead' => true, 'buyerName' => 'Lito Reyes']);

        // the chat is read, with the buyer's profile
        $read = $this->next()['task'];
        $this->assertSame(['mt-' . $t->id, 'mp_thread'], [$read['id'], $read['type']]);
        $this->report($read['id'], true, ['name' => 'Lito Reyes', 'messages' => [['from' => 'them', 'text' => 'Available pa po?']],
            'profile' => ['url' => 'https://www.facebook.com/marketplace/profile/100012345/', 'id' => '100012345']])->assertOk();
        $t->refresh();
        $this->assertSame(['https://www.facebook.com/marketplace/profile/100012345/', '100012345'], [$t->buyerProfileUrl, $t->buyerFbId]);
        // only Facebook's addresses; a person's id makes it their Marketplace profile
        $this->assertSame(['url' => null, 'id' => null], FbmUpkeep::profileAddress(['url' => 'https://evil.test/marketplace/profile/123456/']));
        $this->assertSame(['url' => null, 'id' => null], FbmUpkeep::profileAddress(['url' => 'https://evil.test/facebook.com/marketplace/profile/123456/']));
        $this->assertSame(['url' => 'https://www.facebook.com/marketplace/profile/123456/', 'id' => '123456'], FbmUpkeep::profileAddress(['url' => 'https://www.facebook.com/profile.php?id=123456']));
        $this->assertSame(['url' => 'https://www.facebook.com/lito.reyes.77', 'id' => null], FbmUpkeep::profileAddress(['url' => 'https://www.facebook.com/lito.reyes.77']));

        // then, after the inbox, the profile is read once
        $inbox = $this->nextLater()['task'];
        $this->assertSame('mp_inbox', $inbox['type']);
        $this->report($inbox['id'], true, ['threads' => []])->assertOk();
        $look = $this->nextLater()['task'];
        $this->assertSame(['mb-' . $t->id, 'mp_buyer', 'https://www.facebook.com/marketplace/profile/100012345/', 'Lito Reyes'], [$look['id'], $look['type'], $look['url'], $look['buyerName']]);
        $this->report($look['id'], true, ['name' => 'Lito Reyes', 'rating' => 4.8, 'ratings' => 23, 'url' => 'https://www.facebook.com/marketplace/profile/100012345/', 'id' => '100012345',
            'lines' => ['Lito Reyes', 'Joined Facebook in 2015', 'Lives in Cabanatuan City', 'Highly rated', 'Typically replies within an hour']])->assertOk();
        $info = $t->fresh()->buyerInfo;
        $this->assertSame([4.8, 23, '2015', 'Cabanatuan City', ['Highly rated']], [$info['rating'], $info['ratings'], $info['joined'], $info['lives'], $info['badges']]);
        $this->assertStringContainsString('Typically replies', (string) $info['respond']);
        $this->travel(20)->minutes();
        $this->assertNull(FbmUpkeep::buyerTask($this->newAgent(), $this->uid(), FbMarketplace::settings($this->uid()), FbMarketplace::row($this->uid()), $this->now())['task']);
        // the rating as Facebook writes it on its own lines
        $x = FbmUpkeep::buyerInfo(['lines' => ['4.6', '(12)']]);
        $this->assertSame([4.6, 12], [$x['rating'], $x['ratings']]);
        $this->assertSame([5.0, 0], [FbmUpkeep::buyerInfo(['lines' => ['Rated 5 out of 5']])['rating'], FbmUpkeep::buyerInfo(['lines' => ['No ratings yet']])['ratings']]);

        // the Inbox links the profile with its rating; "Read it again"
        $row = collect($this->actingAs($admin)->getJson(route('fb-marketplace.inbox-data', ['show' => 'all']))->json('data.threads'))->firstWhere('id', $t->id);
        $this->assertSame(['https://www.facebook.com/marketplace/profile/100012345/', 4.8, 23], [$row['profile'], $row['rating'], $row['ratings']]);
        $this->actingAs($admin)->postJson(route('fb-marketplace.thread-action'), ['id' => $t->id, 'action' => 'buyer'])->assertOk();
        $this->assertNull($t->fresh()->buyerInfoAt);
        // switched off in Settings: no profile is read
        FbMarketplace::saveSettings($this->uid(), ['buyerProfiles' => false]);
        $this->travel(20)->minutes();
        $this->assertNull(FbmUpkeep::buyerTask($this->newAgent(), $this->uid(), FbMarketplace::settings($this->uid()), FbMarketplace::row($this->uid()), $this->now())['task']);
    }

    public function test_the_ai_checks_facebooks_pages_at_random_times_and_learns_their_words(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $this->claude();
        $uid = $this->uid();
        $ss = $this->newAgent();
        $c = FbMarketplace::settings($uid);
        $l = $this->listing(['title' => 'Rice thresher', 'status' => 'listed', 'fbListingId' => '5550001', 'importedAt' => $this->now(), 'listedAt' => $this->now()]);
        // a "listing" read from a card only, that was Facebook's own button
        $junk = $this->listing(['title' => 'Sell faster', 'status' => 'listed', 'importedAt' => $this->now()]);
        $t = $this->thread(['listingId' => $l->id, 'buyerName' => 'Lito Reyes', 'lastMessageAt' => $this->now()]);

        // the first check: within the next day or so, at a random minute in the hours
        $this->assertNull(FbmScan::task($ss, $uid, $c, FbMarketplace::row($uid), $this->now())['task']);
        $first = $this->at('nextScanAt');
        $this->assertTrue($first->gt($this->now()) && $first->lte($this->now()->addDays(2)) && FbMarketplace::inHours($c, $first), (string) $first);

        // reads that go wrong twice in a day bring it close (20 to 120 minutes)
        $row = FbMarketplace::row($uid);
        $row->values = array_merge((array) $row->values, ['nextScanAt' => $this->now()->addDays(20)->format('Y-m-d H:i:s')]);
        $row->save();
        FbmScan::issue($uid, 'card', '2 listing(s) not found on Your listings', $this->now());
        $this->assertTrue($this->at('nextScanAt')->gt($this->now()->addDays(19)));
        FbmScan::issue($uid, 'mine', 'Your listings read found none of your listings', $this->now());
        $close = $this->at('nextScanAt');
        $this->assertTrue($close->gte($this->now()->addMinutes(20)) && $close->lte($this->now()->addMinutes(120)), (string) $close);
        $this->assertSame('issues', FbMarketplace::row($uid)->values['scanWhy']);

        // then the pages to look at (an older extension is told to download 1.15.0)
        $this->travel(121)->minutes();
        $old = StudioShareSetting::for($uid)->forceFill(['agentVersion' => '1.14.2']);
        $this->assertStringContainsString('1.15.0', (string) FbmScan::task($old, $uid, $c, FbMarketplace::row($uid), $this->now())['message']);
        $task = FbmScan::task($ss, $uid, $c, FbMarketplace::row($uid), $this->now())['task'];
        $this->assertSame(['mk-' . $uid, 'mp_scan'], [$task['id'], $task['type']]);
        $this->assertSame(['mine', 'inbox', 'chat', 'item', 'create'], array_column($task['pages'], 'kind'));
        $this->assertSame([$t->threadUrl, FbmImport::itemUrl('5550001')], [$task['pages'][2]['url'], $task['pages'][3]['url']]);
        $this->assertNull(FbmScan::task($ss, $uid, $c, FbMarketplace::row($uid), $this->now())['task']);

        // what the pages showed comes back (kept small); the AI reads it next, and the next check is in about 30 days
        $pages = [
            ['kind' => 'mine', 'path' => '/marketplace/you/selling/', 'ok' => false, 'why' => '2 card(s) on the page, none read as yours',
                'lines' => ['Your listings', 'Rice thresher', 'PHP15,000', 'Active · Listed on 20/11/2025', 'Sell faster'], 'controls' => ['Sell faster', 'Share', 'Markahan bilang naibenta'],
                'heads' => ['Your listings'], 'found' => ['yours' => 0, 'cards' => 2, 'bad key 1' => 3]],
            ['kind' => 'chat', 'path' => '/marketplace/t/1/', 'ok' => true, 'why' => '', 'lines' => ['Lito Reyes', 'Lito Reyes is waiting for your response', 'Available pa po?'],
                'controls' => [], 'heads' => [], 'found' => ['messages' => 1]],
        ];
        $this->report('mk-' . $uid, true, ['pages' => $pages])->assertOk();
        $v = FbMarketplace::row($uid)->values;
        $this->assertSame(['yours' => 0, 'cards' => 2], $v['scanAi']['pages'][0]['found']);
        $next = Carbon::parse($v['nextScanAt'], 'Asia/Manila');
        $this->assertTrue($next->gte($this->now()->addDays(24)->startOfDay()) && $next->lte($this->now()->addDays(35)->endOfDay()), (string) $next);

        // the AI: words to learn, and words that are refused (a listing's title, a buyer's name, a price, not on the pages, an unknown list)
        Http::fake(['api.anthropic.com/*' => Http::response($this->answer(['healthy' => false, 'findings' => ['Your listings shows a card the reader did not take as yours.'],
            'add' => ['sellerControl' => ['Markahan bilang naibenta', 'Sell faster', 'Rice thresher', 'PHP15,000', 'Boost now please'], 'notTitle' => ['Sell faster', 'Lito Reyes'],
                'chatSystemLine' => ['*is waiting for your response'], 'bogus' => ['Share']]]))]);
        $this->artisan('fb:marketplace')->assertExitCode(0);
        $state = FbmScan::state($uid);
        $this->assertSame(['notTitle' => ['Sell faster'], 'sellerControl' => ['Markahan bilang naibenta'], 'chatSystemLine' => ['*is waiting for your response']], $state['learned']);
        $this->assertFalse($state['result']['healthy']);
        $this->assertSame('deleted', $junk->fresh()->delete_status);
        $this->assertSame('active', $l->fresh()->delete_status);
        $this->assertTrue(FbmScan::learned($uid, 'chatSystemLine', 'Ana Cruz is waiting for your response'));
        $this->assertTrue(FbmImport::notTitle('Sell faster', $uid));
        $this->assertFalse(FbmImport::notTitle('Sell faster'));

        // every Marketplace step carries them for the extension
        $this->version = '1.15.0';
        $this->travel(3)->minutes();
        $next = $this->next()['task'];
        $this->assertSame('mp_inbox', $next['type']);
        $this->assertSame(['Markahan bilang naibenta'], $next['hints']['sellerControl']);

        // Settings: a learned word forgotten, "Check now", the page
        $this->actingAs($admin)->postJson(route('fb-marketplace.upkeep'), ['action' => 'unlearn', 'list' => 'sellerControl', 'word' => 'Markahan bilang naibenta'])->assertOk();
        $this->assertArrayNotHasKey('sellerControl', FbmScan::hints($uid));
        $this->actingAs($admin)->postJson(route('fb-marketplace.upkeep'), ['action' => 'unlearn', 'list' => 'sellerControl', 'word' => 'Nope'])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('fb-marketplace.upkeep'), ['action' => 'scan'])->assertOk()->assertJsonPath('data.upkeep.scan.why', 'you');
        $this->actingAs($admin)->get(route('fb-marketplace.settings'))->assertOk()->assertSee('Automatic upkeep')->assertSee('Sell faster');
        // Settings save: the upkeep switches and their days, kept in bounds
        $base = ['dayStart' => 7, 'dayEnd' => 22, 'inboxEvery' => 10, 'replyMin' => 1, 'replyMax' => 4, 'repliesPerDay' => 80, 'listingsPerDay' => 5, 'listingGap' => 20, 'publish' => 'auto'];
        $this->actingAs($admin)->postJson(route('fb-marketplace.settings-save'), $base + ['renew' => 1, 'renewDays' => 5, 'buyerProfiles' => 0, 'scan' => 1, 'scanDays' => 14])->assertOk();
        $c = FbMarketplace::settings($uid);
        $this->assertSame([true, 5, false, true, 14], [$c['renew'], $c['renewDays'], $c['buyerProfiles'], $c['scan'], $c['scanDays']]);
        $this->actingAs($admin)->postJson(route('fb-marketplace.settings-save'), $base + ['scan' => 1, 'scanDays' => 2])->assertStatus(422);
    }

    // ---- (2026-12-24) a reply's photos: the Inbox's, a "Send a message" step's, an AI reply's (Sharer 1.16.0) ----

    /** A photo stored as storePhoto() keeps them (Studio storage, folder marketplace). */
    private function stored(string $name = 'p.jpg'): array
    {
        return FbMarketplace::storePhoto($this->uid(), UploadedFile::fake()->image($name, 640, 480));
    }

    public function test_the_admin_replies_with_photos_from_the_inbox_and_the_extension_attaches_them(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        FbMarketplace::row($this->uid())->forceFill(['inboxReadAt' => $this->now()])->save();
        $l = $this->listing(['status' => 'listed', 'photos' => [$this->stored('a.jpg'), $this->stored('b.jpg')]]);
        $t = $this->thread(['listingId' => $l->id]);
        $act = fn (array $body) => $this->actingAs($admin)->post(route('fb-marketplace.thread-action'), ['id' => $t->id, 'action' => 'reply'] + $body, ['Accept' => 'application/json']);

        // nothing to send, a file that is no photo, too many: refused
        $act(['text' => ''])->assertStatus(422);
        $act(['photos' => [UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')]])->assertStatus(422);
        $act(['listingPhotos' => range(0, 10)])->assertStatus(422);
        $this->assertSame(0, FbmMessage::where('threadId', $t->id)->count());

        // photos only: the listing's second (a place it has no photo at is left out) and one of the admin's own
        $res = $act(['text' => '', 'listingPhotos' => [1, 7], 'photos' => [UploadedFile::fake()->image('c.jpg', 640, 480)]])->assertOk();
        $this->assertStringContainsString(FbMarketplace::PHOTO_AGENT, $res->json('message'));   // this extension is older
        $m = FbmMessage::where('threadId', $t->id)->first();
        $this->assertSame(['', 'queued', 'admin', 2], [$m->body, $m->status, $m->author, $m->photoCount()]);
        $this->assertSame($l->photos[1]['path'], $m->photos[0]['path']);
        $this->assertTrue(FbMarketplace::isPhotoPath($m->photos[1]['path'], $this->uid()));
        $this->assertSame('(2 photos)', $m->shown());
        $trail = fn () => implode("\n", array_column((array) $t->fresh()->trail, 'text'));
        $this->assertStringContainsString('You wrote: "(2 photos)"', $trail());
        // the chat shows its photos, the listing's to pick from, and that the extension is too old for them
        $d = $this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $t->id]))->assertOk()->json('data');
        $this->assertSame([2, 2, false], [count($d['messages'][0]['photos']), count($d['listing']['photos']), $d['photosOk']]);
        $this->get($d['messages'][0]['photos'][1])->assertOk();
        $this->get(route('fb-marketplace.photo', ['m' => $m->id, 'i' => 0]))->assertStatus(403);   // signed links only

        // an extension older than 1.16.0 sends no reply with photos (it holds them)
        $task = $this->next()['task'];
        $this->assertTrue($task === null || $task['type'] !== 'mp_send', json_encode($task));
        $this->assertSame('queued', $m->fresh()->status);

        // 1.16.0: the reply goes with its photos to download, and they are reported as taken
        $this->version = FbMarketplace::PHOTO_AGENT;
        $task = $this->nextLater(2)['task'];
        $this->assertSame(['ms-' . $m->id, 'mp_send', '', 2], [$task['id'], $task['type'], $task['text'], count($task['media'])]);
        $this->assertSame(['image', 'image/jpeg'], [$task['media'][0]['mediaKind'], $task['media'][0]['mime']]);
        $this->get($task['media'][0]['mediaUrl'])->assertOk();
        $this->report($task['id'], true, ['state' => 'sent', 'photos' => 2, 'messages' => []])->assertOk();
        $this->assertSame('sent', $m->fresh()->status);
        $this->assertStringContainsString('Sent: "(2 photos)"', $trail());
        // its words and a photo together
        $act(['text' => 'Eto po ang actual.', 'listingPhotos' => [0]])->assertOk();
        $two = FbmMessage::where('threadId', $t->id)->orderByDesc('id')->first();
        $this->assertSame(['Eto po ang actual.', 1, 'Eto po ang actual. (+ 1 photo)'], [$two->body, $two->photoCount(), $two->shown()]);
        $this->travel(2)->minutes();
        $task = $this->next()['task'];
        $this->assertSame(['ms-' . $two->id, 'Eto po ang actual.', 1], [$task['id'], $task['text'], count($task['media'])]);
        // a chat that does not take photos: tried again, then handed over (and the AI's page check looks sooner)
        $this->report($task['id'], false, [], ['code' => 'no_photo_box', 'message' => 'The chat\'s photo button was not found.'])->assertOk();
        $this->assertSame(['queued', 1], [$two->fresh()->status, $two->fresh()->tries]);
        $this->assertNotEmpty(FbMarketplace::row($this->uid())->values['scanIssues'] ?? []);
    }

    public function test_a_flow_sends_photos_from_a_send_step_and_from_the_ai_when_the_buyer_asks(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $this->claude();
        $l = $this->listing(['status' => 'listed', 'photos' => [$this->stored('a.jpg'), $this->stored('b.jpg'), $this->stored('c.jpg')]]);

        // the flow page adds a photo to a step: stored, with a link to show it (signed: a changed path is refused)
        $up = $this->actingAs($admin)->post(route('fb-marketplace.flow-photo'), ['photo' => UploadedFile::fake()->image('extra.png', 300, 300)], ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->assertTrue(FbMarketplace::isPhotoPath($up['path'], $this->uid()));
        $this->get($up['url'])->assertOk();
        $this->get(str_replace(rawurlencode($up['path']), rawurlencode('studio/1/marketplace/2026/12/' . str_repeat('a', 32) . '.png'), $up['url']))->assertStatus(403);
        $this->actingAs($admin)->post(route('fb-marketplace.flow-photo'), ['photo' => UploadedFile::fake()->create('x.gif', 5, 'image/gif')], ['Accept' => 'application/json'])->assertStatus(422);
        $own = ['path' => $up['path'], 'name' => 'extra.png', 'mime' => 'image/png', 'sizeBytes' => 100];

        // a "Send a message" step of photos only: the listing's it ticks, by place, and its own; never a path DS AXIS did not store
        $graph = ['version' => 1, 'steps' => [['id' => 's', 'kind' => 'start', 'data' => []],
            ['id' => 'a', 'kind' => 'send', 'data' => ['text' => '', 'listingPhotos' => [2, 0, 0, 9, -1, 'x'], 'images' => [$own, ['path' => '../../.env'], ['path' => 'studio/1/studio/2026/12/' . str_repeat('b', 32) . '.jpg']]]],
            ['id' => 'w', 'kind' => 'wait_reply', 'data' => ['amount' => 1, 'unit' => 'days'], 'branches' => [
                ['key' => 'replied', 'label' => 'Replied', 'steps' => [['id' => 'r', 'kind' => 'reply', 'data' => ['instruction' => 'Answer them.', 'photos' => true, 'images' => [$own]]]]],
                ['key' => 'no_reply', 'label' => 'No reply', 'steps' => [['id' => 'e', 'kind' => 'end', 'data' => []]]],
            ]],
        ]];
        $g = FbmGraph::from($graph)->validate();
        $this->assertTrue($g->isValid(), (string) $g->firstError());
        $this->assertSame([[0, 2, 9], 1], [$g->node('a')['data']['listingPhotos'], count($g->node('a')['data']['images'])]);
        $this->assertSame([true, 1], [$g->node('r')['data']['photos'], count($g->node('r')['data']['images'])]);
        $empty = FbmGraph::from(['version' => 1, 'steps' => [['id' => 's', 'kind' => 'start', 'data' => []], ['id' => 'a', 'kind' => 'send', 'data' => ['text' => ' ']]]])->validate();
        $this->assertStringContainsString('Write the message or add photos.', (string) $empty->firstError());
        $flow = FbmFlow::create(['usersId' => $this->uid(), 'name' => 'With photos', 'graph' => $g->toJson(), 'isOn' => true, 'isDefault' => false, 'listingId' => $l->id, 'delete_status' => 'active']);
        // the flow page: the listing's photos to tick, and links for the photos added to its steps
        $ctx = $this->actingAs($admin)->getJson(route('fb-marketplace.flow-get', ['id' => $flow->id]))->assertOk()->json('data.context');
        $this->assertSame([3, [$up['path']]], [count($ctx['listing']['photos']), array_keys($ctx['photoUrls'])]);

        $t = $this->thread(['listingId' => $l->id]);
        FbmEngine::start($t, $this->now());
        $m = FbmMessage::where('threadId', $t->id)->first();
        // the listing's first and third (it has no tenth), then the step's own
        $this->assertSame(['', 3], [$m->body, $m->photoCount()]);
        $this->assertSame([$l->photos[0]['path'], $l->photos[2]['path'], $up['path']], array_column($m->photos, 'path'));
        $this->assertStringContainsString('Queued: "(3 photos)"', implode("\n", array_column((array) $t->fresh()->trail, 'text')));

        // the buyer asks for pictures: the AI answers and its photos go along (every one of the listing's, then the step's own)
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->answer(['text' => 'Eto po ang pictures.', 'unsure' => false, 'why' => '', 'photos' => true]))
            ->push($this->answer(['text' => 'Opo, available pa.', 'unsure' => false, 'why' => '', 'photos' => false]))
            ->push($this->answer(['text' => 'Eto po.', 'unsure' => false, 'why' => '', 'photos' => true]))]);
        $m->forceFill(['status' => 'sent', 'sentAt' => $this->now()])->save();
        FbMarketplace::ingest($this->uid(), $t->fresh(), [['from' => 'them', 'text' => 'Actual pics po?']], $this->now());
        $ai = FbmMessage::where('threadId', $t->id)->where('id', '>', $m->id)->where('direction', 'out')->first();
        $this->assertSame(['Eto po ang pictures.', 4], [$ai->body, $ai->photoCount()]);
        $asked = json_encode(Http::recorded()[0][0]->data());
        $this->assertStringContainsString('4 photos', $asked);
        $this->assertStringContainsString('(3 photos)', $asked);   // what was sent before, as the AI reads the chat
        // "Try it" on the step says the photos would go
        $try = $this->actingAs($admin)->postJson(route('fb-marketplace.flow-try'), ['kind' => 'reply', 'step' => json_encode($g->node('r')['data']), 'text' => 'Available pa?', 'flowId' => $flow->id])->assertOk();
        $this->assertSame(0, $try->json('data.photos'));
        // a step without "photos" never sends them, whatever the AI says
        $plain = FbmAi::reply($t, $l, [['direction' => 'in', 'body' => 'Pics?']], 'Answer.', FbMarketplace::settings($this->uid()));
        $this->assertFalse($plain['photos']);
    }
    /**
     * 2026-12-24 (the user: "marketplace manager captured notification not from marketplace"): Facebook's "New notification"
     * pop-up on the inbox page came in as a chat (Sharer 1.14.0-1.17.0). Such rows are refused from any extension and from the
     * AI's read of the page, the ones already in are taken out (the migration), and the Overview asks for Sharer 1.17.1.
     */
    public function test_facebooks_notifications_never_come_in_as_chats_and_the_ones_in_are_taken_out(): void
    {
        $admin = $this->admin();
        $pump = $this->listing(['title' => 'DC Solar Pump 1500w', 'status' => 'listed']);
        $titles = FbMarketplace::titlesOf($this->uid());

        $this->assertNotNull(FbmImport::notChat('New notification', 'Your ad for Oops, Mine Co. is scheduled or running.', 'Your ad for Oops, Mine Co. is scheduled or running.'));
        $this->assertNotNull(FbmImport::notChat('Meta Business Suite', '', 'Your boosted post is performing better than 80% of posts'));
        $this->assertNotNull(FbmImport::notChat('Lito Cruz', '', 'Lito Cruz commented on your post.'));
        $this->assertNotNull(FbmImport::notChat('Ana Reyes', 'Ana Reyes reacted to your photo', ''));
        // real chats, whatever their last line says
        $this->assertNull(FbmImport::notChat('Ana Reyes', 'Old bike', 'Your post po ba ito? Available pa?'));
        $this->assertNull(FbmImport::notChat('Lito Cruz', 'DC Solar Pump 1500w', 'You marked the listing as Sold.', $this->uid(), $titles));
        $this->assertNull(FbmImport::notChat('Lito Cruz', $pump->title, 'Your ad is running daw po?', $this->uid(), $titles));
        $this->assertNull(FbmImport::notChat('Lito Cruz', 'Old bike', 'Is this still available?'));
        $this->assertTrue(FbmImport::notTitle('Your ad for Oops, Mine Co. is scheduled or running.'));
        $this->assertFalse(FbmImport::notTitle($pump->title));

        // an inbox read with the pop-up among the rows: only the chats come in
        $got = FbMarketplace::takeChats($this->uid(), [
            ['key' => 'p-lito', 'url' => '', 'name' => 'Lito Cruz', 'title' => $pump->title, 'snippet' => 'Is this still available?', 'unread' => true, 'role' => 'selling', 'when' => '13:20', 'open' => ['name' => 'Lito Cruz', 'title' => $pump->title]],
            ['key' => 'p-notice', 'url' => '', 'name' => 'New notification', 'title' => '', 'snippet' => 'Your ad for Oops, Mine Co. is scheduled or running.', 'unread' => false, 'role' => 'selling', 'when' => '1m', 'open' => ['name' => 'New notification', 'title' => '']],
            ['key' => 'a-suite', 'url' => '', 'name' => 'Meta Business Suite', 'title' => 'Your Page got 3 new followers this week', 'snippet' => 'Your Page got 3 new followers this week', 'unread' => false, 'role' => 'selling', 'when' => '2h', 'open' => ['name' => 'Meta Business Suite', 'title' => '']],
        ], 'inbox', false, false, $this->now());
        $this->assertSame([1, 1, 2], [$got['taken'], $got['new'], $got['notices']]);
        $this->assertSame(['p-lito'], FbmThread::active()->forUser($this->uid())->pluck('threadKey')->all());

        // the ones that came in before: out, with their messages, each logged; a real chat stays, also one you answered
        $notice = $this->thread(['threadKey' => 'p-old-notice', 'threadUrl' => null, 'buyerName' => 'New notification', 'listingTitle' => 'Your ad for Oops, Mine Co. is scheduled or running.',
            'snippet' => 'Your ad for Oops, Mine Co. is scheduled or running.', 'context' => ['open' => ['name' => 'New notification', 'title' => 'Your ad for Oops, Mine Co. is scheduled or running.']]]);
        FbmMessage::create(['usersId' => $this->uid(), 'threadId' => $notice->id, 'direction' => 'in', 'body' => 'Your ad for Oops, Mine Co. is scheduled or running.',
            'fingerprint' => FbMarketplace::fingerprint('in', 'x'), 'status' => 'read', 'delete_status' => 'active']);
        $real = $this->thread(['buyerName' => 'Ana Reyes', 'listingTitle' => 'Old bike', 'snippet' => 'Available pa?']);
        (require base_path('database/migrations/2026_12_24_600000_fb_marketplace_notices_out.php'))->up();
        $this->assertSame('deleted', $notice->fresh()->delete_status);
        $this->assertSame(0, FbmMessage::where('threadId', $notice->id)->where('delete_status', 'active')->count());
        $this->assertSame('active', $real->fresh()->delete_status);
        $this->assertTrue(FbmLog::where('usersId', $this->uid())->where('threadId', $notice->id)->where('message', 'like', '%one of Facebook\'s notifications%')->exists());
        $this->assertNotContains($notice->id, $this->threadIds(['show' => 'all']));

        // the Overview asks for the Sharer extension that reads unread chats and leaves the pop-up out
        $this->paired();
        StudioShareSetting::for($this->uid())->forceFill(['agentVersion' => '1.15.0'])->save();
        $ext = $this->actingAs($admin)->getJson(route('fb-marketplace.data'))->assertOk()->json('data.status.extension');
        $this->assertSame([false, FbMarketplace::INBOX_AGENT], [$ext['inbox'], $ext['inboxVersion']]);
        StudioShareSetting::for($this->uid())->forceFill(['agentVersion' => FbMarketplace::INBOX_AGENT])->save();
        $this->assertTrue($this->actingAs($admin)->getJson(route('fb-marketplace.data'))->assertOk()->json('data.status.extension.inbox'));
    }

    /** (2027-01-01, the user: "in facebook marketplace manager, there are times it gets chat history and not marketplace chats") */
    public function test_your_own_messenger_chats_never_come_in_as_marketplace_chats_and_the_ones_in_are_taken_out(): void
    {
        $uid = $this->uid();
        $pump = $this->listing(['title' => 'DC Solar Pump 1500w', 'status' => 'listed']);
        $row = fn (string $id, array $over) => array_merge(['key' => $id, 'url' => 'https://www.facebook.com/messages/t/' . $id . '/', 'snippet' => 'Hello', 'unread' => true, 'when' => '2h'], $over);
        // a chat here already, read from the inbox page without its address
        $maria = $this->thread(['threadKey' => 'p-maria', 'threadUrl' => null, 'buyerName' => 'Maria Santos', 'listingTitle' => '', 'context' => ['source' => 'inbox', 'open' => ['name' => 'Maria Santos', 'title' => '']]]);

        // Messenger's list read before its Marketplace chats showed: your own chats (no item on their row) stay out
        $got = FbMarketplace::takeChats($uid, [
            $row('6601', ['name' => 'Tita Baby', 'title' => '', 'snippet' => 'Kumain ka na?']),
            $row('6602', ['name' => 'Pedro Lim', 'title' => 'Mountain bike', 'snippet' => 'Is this still available?']),
            $row('6603', ['name' => $pump->title, 'title' => '', 'snippet' => 'Wala pa po']),   // (a row whose first line is one of your listings)
            $row('6604', ['name' => 'Carlo Dee', 'title' => 'Barkada 2010', 'dot' => false]),   // (1.21.0: no "Buyer · Item" line on the row)
            $row('6605', ['name' => 'Ana Reyes', 'title' => 'Water pump', 'dot' => true]),
            // your own chat with a buyer who is here: never taken for their Marketplace chat by the name alone
            $row('6606', ['name' => 'Maria Santos', 'title' => '', 'snippet' => 'Ingat ka']),
        ], 'messenger', false, false, $this->now());
        $this->assertSame([3, 3, 3], [$got['taken'], $got['new'], $got['personal']]);
        $this->assertEqualsCanonicalizing(['p-maria', '6602', '6603', '6605'], FbmThread::active()->forUser($uid)->pluck('threadKey')->all());
        $this->assertSame(['p-maria', ''], [$maria->fresh()->threadKey, (string) $maria->fresh()->threadUrl]);
        $this->assertSame($pump->id, (int) FbmThread::where('threadKey', '6603')->value('listingId'));

        // a chat that is here already is still read, whatever its row shows
        $lito = $this->thread(['threadKey' => '6610', 'threadUrl' => 'https://www.facebook.com/messages/t/6610/', 'buyerName' => 'Lito Ramos', 'listingTitle' => 'Rice thresher', 'context' => ['source' => 'messenger']]);
        $again = FbMarketplace::takeChats($uid, [$row('6610', ['name' => 'Lito Ramos', 'title' => '', 'snippet' => 'Sige po, bukas'])], 'messenger', false, false, $this->now());
        $this->assertSame([1, 0, 0], [$again['taken'], $again['new'], $again['personal']]);
        $this->assertSame('Sige po, bukas', $lito->fresh()->snippet);
        // and the Marketplace inbox page's rows are its chats, with or without the item on them
        $inbox = FbMarketplace::takeChats($uid, [['key' => 'p-lola', 'url' => '', 'name' => 'Lola Nena', 'title' => '', 'snippet' => 'Magkano po?', 'unread' => true, 'role' => 'selling', 'when' => '1h',
            'open' => ['name' => 'Lola Nena', 'title' => '']]], 'inbox', false, false, $this->now());
        $this->assertSame([1, 1, 0], [$inbox['taken'], $inbox['new'], $inbox['personal']]);

        // the regular read says what it left out
        FbmThread::where('usersId', $uid)->update(['needsRead' => false]);
        $this->paired();
        $this->on();
        $t = $this->next()['task'];
        $this->assertSame('mi-' . $uid, $t['id']);
        $said = $this->report($t['id'], true, ['source' => 'messenger', 'threads' => [$row('6620', ['name' => 'Kuya Jun', 'title' => ''])]])->assertOk()->json('data.message');
        $this->assertStringContainsString('1 of your own Messenger chat(s) left out', $said);
        $this->assertFalse(FbmThread::where('threadKey', '6620')->exists());

        // the ones that came in before: out with their messages, each logged; a chat with an item, your answer or a listing stays
        $own = $this->thread(['threadKey' => '7701', 'buyerName' => 'Tita Baby', 'listingTitle' => '', 'role' => 'unsure', 'context' => ['source' => 'messenger']]);
        FbmMessage::create(['usersId' => $uid, 'threadId' => $own->id, 'direction' => 'in', 'body' => 'Kumain ka na?', 'fingerprint' => FbMarketplace::fingerprint('in', 'Kumain ka na?'), 'status' => 'read', 'delete_status' => 'active']);
        $answered = $this->thread(['threadKey' => '7702', 'buyerName' => 'Ben Cruz', 'listingTitle' => '', 'context' => ['source' => 'messenger']]);
        FbmMessage::create(['usersId' => $uid, 'threadId' => $answered->id, 'direction' => 'out', 'author' => 'admin', 'body' => 'Available pa po', 'fingerprint' => FbMarketplace::fingerprint('out', 'Available pa po'), 'status' => 'sent', 'delete_status' => 'active']);
        $item = $this->thread(['threadKey' => '7703', 'buyerName' => 'Rosa Lim', 'listingTitle' => 'Water pump', 'context' => ['source' => 'messenger']]);
        $onListing = $this->thread(['threadKey' => '7704', 'buyerName' => 'Jose Tan', 'listingTitle' => '', 'listingId' => $pump->id, 'context' => ['source' => 'messenger']]);
        (require base_path('database/migrations/2027_01_01_100000_fb_comments_and_marketplace_repeats.php'))->up();
        $this->assertSame('deleted', $own->fresh()->delete_status);
        $this->assertSame(0, FbmMessage::where('threadId', $own->id)->where('delete_status', 'active')->count());
        $this->assertTrue(FbmLog::where('usersId', $uid)->where('threadId', $own->id)->where('message', 'like', '%one of your own Messenger chats%')->exists());
        foreach ([$answered, $item, $onListing, $maria, $lito] as $x) {
            $this->assertSame('active', $x->fresh()->delete_status, $x->buyerName);
        }
        // never back, however Messenger shows it again
        FbMarketplace::takeChats($uid, [$row('7701', ['name' => 'Tita Baby', 'title' => 'Mountain bike'])], 'messenger', false, false, $this->now());
        $this->assertSame('deleted', $own->fresh()->delete_status);
        $this->assertSame(0, FbmImport::takeOutPersonal($uid));
    }

    /** (2026-12-25, the user: "in the marketplace inbox can you have a button to recheck inbox manually") */
    public function test_check_the_inbox_now_reads_it_before_its_time_outside_the_hours_and_with_the_manager_off(): void
    {
        $this->paired();
        $this->on();
        $admin = $this->admin();
        $inbox = fn () => $this->actingAs($admin)->getJson(route('fb-marketplace.inbox-data'))->assertOk()->json('data.check');
        $press = fn () => $this->actingAs($admin)->postJson(route('fb-marketplace.inbox-check'))->assertOk();

        // the regular read, then nothing until its next time (10 minutes)
        $t1 = $this->next()['task'];
        $this->assertSame('mi-' . $this->uid(), $t1['id']);
        $this->assertTrue($inbox()['going']);
        $this->report($t1['id'], true, ['threads' => []])->assertOk();
        $this->assertNull($this->nextLater()['task']);
        $this->assertSame([false, false], [$inbox()['asked'], $inbox()['going']]);
        $this->assertNotNull($inbox()['readAt']);

        // pressed: read at the next step, before its time, once
        $this->assertTrue($press()->json('data.check.asked'));
        $t2 = $this->nextLater()['task'];
        $this->assertSame(['mi-' . $this->uid(), 'mp_inbox'], [$t2['id'], $t2['type']]);
        $this->assertSame([false, true], [$inbox()['asked'], $inbox()['going']]);
        // a press while it reads asks for nothing more
        $this->assertStringContainsString('right now', $press()->json('message'));
        $this->assertFalse(FbMarketplace::inboxAsked(FbMarketplace::row($this->uid())));
        $this->report($t2['id'], true, ['threads' => []])->assertOk();
        $this->assertNull($this->nextLater()['task']);

        // outside the hours (22:00-7:00): nothing by itself; pressed, the inbox and then its new chat are read, nothing is answered
        $this->travelTo(Carbon::parse('2026-11-25 23:30:00', 'Asia/Manila'));
        $this->assertNull($this->next()['task']);
        $press();
        $t3 = $this->next()['task'];
        $this->assertSame('mp_inbox', $t3['type']);
        $this->report($t3['id'], true, ['threads' => [
            ['key' => '333', 'url' => 'https://www.facebook.com/messages/t/333/', 'name' => 'Night Buyer', 'title' => 'Rice thresher', 'snippet' => 'Available?', 'unread' => true, 'role' => 'selling'],
        ]])->assertOk();
        $night = FbmThread::where('threadKey', '333')->first();
        $this->assertTrue((bool) $night->needsRead);
        $t4 = $this->nextLater()['task'];
        $this->assertSame(['mt-' . $night->id, 'mp_thread'], [$t4['id'], $t4['type']]);
        $this->report($t4['id'], true, ['messages' => [['from' => 'them', 'text' => 'Available pa po?']]])->assertOk();
        $this->assertSame(0, FbmMessage::where('direction', 'out')->count());
        // 20 minutes on, the hours are closed again
        $this->travel(FbMarketplace::CHECK_MINUTES + 1)->minutes();
        $this->assertNull($this->next()['task']);

        // with the manager off: the extension has work only once pressed
        $this->travelTo(Carbon::parse('2026-11-26 10:00:00', 'Asia/Manila'));
        FbMarketplace::saveSettings($this->uid(), array_merge(FbMarketplace::settings($this->uid()), ['enabled' => false]));
        $this->assertFalse($this->api('GET', '/ping')->json('data.marketplaceEnabled'));
        $press();
        $this->assertTrue($this->api('GET', '/ping')->json('data.marketplaceEnabled'));
        $this->assertSame('mp_inbox', $this->next()['task']['type']);

        // paused: refused with the reason
        FbMarketplace::row($this->uid())->forceFill(['pausedUntil' => $this->now()->addHour(), 'pauseReason' => 'Facebook asked to check the account'])->save();
        $this->actingAs($admin)->postJson(route('fb-marketplace.inbox-check'))->assertStatus(422)->assertJsonFragment(['success' => false]);
        $this->actingAs($admin)->get(route('fb-marketplace.inbox'))->assertOk()->assertSee('Check the inbox now');
    }

    public function test_the_chats_waiting_for_an_answer_are_counted_on_every_page_and_asked_for_again(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $uid = $this->uid();
        $count = fn () => $this->actingAs($admin)->getJson(route('fb-marketplace.waiting'))->assertOk()->json('data');
        $out = fn (FbmThread $t, string $status) => FbmMessage::create(['usersId' => $uid, 'threadId' => $t->id, 'direction' => 'out', 'body' => 'Available pa po.', 'fingerprint' => 'fp-' . $status . '-' . $t->id,
            'status' => $status, 'author' => 'flow', 'dueAt' => $this->now(), 'delete_status' => 'active']);
        $l = $this->sold();
        $flow = $this->flow();

        // waiting: the buyer wrote last; handed to you; a reply for your OK; a flow that ended without answering
        $wrote = $this->thread(['buyerName' => 'Ana Reyes', 'lastFrom' => 'them', 'unseen' => true, 'snippet' => 'Available pa?', 'lastMessageAt' => $this->now()->subMinutes(5)]);
        $handed = $this->thread(['buyerName' => 'Ben Cruz', 'status' => 'needs_you', 'handoffReason' => 'They asked for the lowest price.', 'lastFrom' => 'me', 'lastMessageAt' => $this->now()->subHour()]);
        $approve = $this->thread(['buyerName' => 'Carla Diaz', 'lastFrom' => 'me', 'lastMessageAt' => $this->now()->subHours(2)]);
        $out($approve, 'review');
        $ended = $this->thread(['buyerName' => 'Dino Lim', 'lastFrom' => 'them', 'flowId' => $flow->id, 'runStatus' => 'done', 'listingId' => $l->id, 'lastMessageAt' => $this->now()->subDay()]);
        // not waiting: yours last; a reply on its way; ignored or done; a switched-on flow answering it; a listing not needed
        $this->thread(['buyerName' => 'Ella Tan', 'lastFrom' => 'me']);
        $out($this->thread(['buyerName' => 'Fe Go', 'lastFrom' => 'them']), 'queued');
        $this->thread(['buyerName' => 'Gil Ong', 'lastFrom' => 'them', 'status' => 'ignored']);
        $this->thread(['buyerName' => 'Hana Uy', 'lastFrom' => 'them', 'status' => 'closed']);
        $working = $this->thread(['buyerName' => 'Ivo Sy', 'lastFrom' => 'them', 'flowId' => $flow->id, 'runStatus' => 'active', 'listingId' => $l->id, 'lastMessageAt' => $this->now()->subDays(2)]);
        $gone = $this->listing(['title' => 'Old cart', 'status' => 'listed', 'notNeeded' => true]);
        $this->thread(['buyerName' => 'Jo Lee', 'lastFrom' => 'them', 'listingId' => $gone->id, 'listingTitle' => 'Old cart']);

        $d = $count();
        $this->assertTrue($d['used']);
        $this->assertSame([4, 1], [$d['count'], $d['unread']]);
        // newest first, each opening its chat in the Inbox
        $this->assertSame(['Ana Reyes', 'Ben Cruz', 'Carla Diaz', 'Dino Lim'], array_column($d['items'], 'name'));
        $this->assertSame([null, 'Needs you', 'Reply to approve', null], array_column($d['items'], 'why'));
        $this->assertSame(['Available pa?', 'They asked for the lowest price.'], [$d['items'][0]['line'], $d['items'][1]['line']]);
        $this->assertStringContainsString('fb-marketplace-inbox?id=' . $wrote->id, $d['items'][0]['url']);
        // the Inbox's "Waiting for you" shows the same chats
        $inbox = $this->actingAs($admin)->getJson(route('fb-marketplace.inbox-data', ['waiting' => 1]))->assertOk()->json('data');
        $this->assertSame(4, $inbox['counts']['waiting']);
        $this->assertEqualsCanonicalizing([$wrote->id, $handed->id, $approve->id, $ended->id], array_column($inbox['threads'], 'id'));
        $this->assertSame(4, $inbox['waiting']['count']);

        // how the inbox is read: the extension not seen yet, then every 10 minutes in the hours, then switched off
        $this->assertFalse($d['reads']['ok']);
        $this->assertStringContainsString('has not asked for work yet', $d['reads']['note']);
        $this->next();
        $this->assertSame([true, 'Read by itself every 10 minutes.'], [$count()['reads']['ok'], substr($count()['reads']['note'], 0, 32)]);

        // on a page outside the Marketplace manager: the top bar's icon and the sidebar's badges, kept up to date by the icon
        $page = $this->actingAs($admin)->get(route('studio.index'))->assertOk();
        $page->assertSee('id="fbmWaiting"', false)->assertSee('data-fbm-waiting-count', false)->assertSee(str_replace('/', '\/', route('fb-marketplace.waiting')), false)
            ->assertSee('Marketplace chats waiting for your answer">4</span>', false);

        // the flow answering one is switched off: it waits for you too
        $flow->forceFill(['isOn' => false])->save();
        $this->assertSame(5, $count()['count']);
        $this->assertContains('Ivo Sy', array_column($count()['items'], 'name'));
        // you answer one, Ignore another: off the number
        $this->actingAs($admin)->postJson(route('fb-marketplace.thread-action'), ['id' => $wrote->id, 'action' => 'reply', 'text' => 'Opo, available pa.'])->assertOk();
        $this->actingAs($admin)->postJson(route('fb-marketplace.thread-action'), ['id' => $working->id, 'action' => 'ignore'])->assertOk();
        $this->assertSame(3, $count()['count']);

        FbMarketplace::saveSettings($uid, ['enabled' => false]);
        $this->assertStringContainsString('the manager is switched off', $count()['reads']['note']);

        // someone who never opened the manager: no icon, nothing counted
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->getJson(route('fb-marketplace.waiting'))->assertOk()->assertJsonPath('data.used', false)->assertJsonPath('data.count', 0);
        $this->actingAs($other)->get(route('studio.index'))->assertOk()->assertDontSee('id="fbmWaiting"', false);
    }

    /**
     * (2026-12-26, the user: "it still says needs you even if i already sent a message and it
     * worked") Answering a chat that needs you takes it out of Needs you and the waiting number;
     * it is yours: no flow answers it, and the buyer's next message makes it need you again.
     */
    public function test_a_chat_that_needed_you_does_not_any_more_once_you_answer_it(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $this->simpleFlow();
        $t = $this->thread(['listingId' => $this->sold()->id]);
        $said = [['from' => 'them', 'text' => 'Available pa?']];
        FbMarketplace::ingest($this->uid(), $t, $said, $this->now());
        $hi = FbmMessage::where('direction', 'out')->firstOrFail();
        $hi->forceFill(['status' => 'sent', 'sentAt' => $this->now()])->save();
        $said = array_merge($said, [['from' => 'me', 'text' => $hi->body], ['from' => 'them', 'text' => 'Pwede po bukas?']]);
        FbMarketplace::ingest($this->uid(), $t->fresh(), $said, $this->now());
        $t->refresh();
        $this->assertSame(['needs_you', 'done', 'They answered.'], [$t->status, $t->runStatus, $t->handoffReason]);
        $this->assertSame(1, FbmWaiting::summary($this->uid(), true)['count']);

        // you answer from DS AXIS: it does not need you any more (the flow stays out of it)
        $this->actingAs($admin)->postJson(route('fb-marketplace.thread-action'), ['id' => $t->id, 'action' => 'reply', 'text' => 'Sige po, bukas 3pm.'])->assertOk();
        $t->refresh();
        $this->assertSame(['open', null, true], [$t->status, $t->handoffReason, FbmEngine::isYours($t)]);
        $this->assertSame(0, FbmWaiting::summary($this->uid(), true)['count']);
        $this->assertSame(0, FbMarketplace::needsYouCount($this->uid()));
        $mine = FbmMessage::where('author', 'admin')->firstOrFail();
        $task = $this->nextLater()['task'];
        $this->assertSame('ms-' . $mine->id, $task['id']);
        $said[] = ['from' => 'me', 'text' => 'Sige po, bukas 3pm.'];
        $this->report($task['id'], true, ['state' => 'sent'])->assertOk();
        $t->refresh();
        $this->assertSame(['sent', 'open', 'me'], [$mine->fresh()->status, $t->status, $t->lastFrom]);
        $this->assertSame(0, FbmWaiting::summary($this->uid(), true)['count']);
        $one = $this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $t->id]))->assertOk()->json('data');
        $this->assertSame([true, null], [$one['yours'], $one['wouldFlow']]);

        // they write again: it needs you again, and no flow starts over on it
        $said[] = ['from' => 'them', 'text' => 'Saan po kayo banda?'];
        FbMarketplace::ingest($this->uid(), $t->fresh(), $said, $this->now());
        $t->refresh();
        $this->assertSame(['needs_you', 'They wrote again after your answer.', 'done'], [$t->status, $t->handoffReason, $t->runStatus]);
        $this->assertSame(0, FbmMessage::where('threadId', $t->id)->where('author', 'flow')->whereIn('status', ['queued', 'review'])->count());
        $this->assertSame(1, FbmWaiting::summary($this->uid(), true)['count']);

        // you answer on Facebook itself: the same
        $said[] = ['from' => 'me', 'text' => 'SM Fairview po, sa may entrance.'];
        FbMarketplace::ingest($this->uid(), $t->fresh(), $said, $this->now());
        $t->refresh();
        $this->assertSame(['open', null, true], [$t->status, $t->handoffReason, FbmEngine::isYours($t)]);
        $this->assertSame(0, FbmWaiting::summary($this->uid(), true)['count']);

        // a reply you approve in a chat that needs you, or one you send again: the same
        $t->forceFill(['status' => 'needs_you', 'handoffReason' => 'Haggling.'])->save();
        $hold = FbmMessage::create(['usersId' => $this->uid(), 'threadId' => $t->id, 'direction' => 'out', 'body' => 'Sige po, 14,000 po ang lowest.', 'author' => 'flow',
            'fingerprint' => FbMarketplace::fingerprint('out', 'Sige po, 14,000 po ang lowest.'), 'status' => 'review', 'delete_status' => 'active']);
        $this->actingAs($admin)->postJson(route('fb-marketplace.thread-action'), ['id' => $t->id, 'action' => 'approve', 'messageId' => $hold->id])->assertOk();
        $this->assertSame('open', $t->fresh()->status);
        $hold->forceFill(['status' => 'failed', 'error' => 'It did not go.'])->save();
        $t->forceFill(['status' => 'needs_you', 'handoffReason' => 'A message could not be sent: It did not go.'])->save();
        $this->actingAs($admin)->postJson(route('fb-marketplace.thread-action'), ['id' => $t->id, 'action' => 'retry', 'messageId' => $hold->id])->assertOk();
        $this->assertSame('open', $t->fresh()->status);
        $hold->forceFill(['status' => 'cancelled'])->save();

        // Back to the flow: not yours any more, the flow answers their next message
        $this->actingAs($admin)->postJson(route('fb-marketplace.thread-action'), ['id' => $t->id, 'action' => 'handback'])->assertOk();
        $this->assertFalse(FbmEngine::isYours($t->fresh()));
        $said[] = ['from' => 'them', 'text' => 'Sige po, salamat!'];
        FbMarketplace::ingest($this->uid(), $t->fresh(), $said, $this->now());
        $t->refresh();
        $this->assertSame(['open', 'waiting'], [$t->status, $t->runStatus]);
        $this->assertSame(1, FbmMessage::where('threadId', $t->id)->where('author', 'flow')->where('status', 'queued')->count());

        // once, on deploy: the chats answered before this are put right
        $handed = [['at' => $this->now()->subHours(3)->format('Y-m-d H:i:s'), 'step' => 'h', 'text' => 'Handed to you: They want to buy.']];
        $make = function (array $over, array $messages) {
            $c = $this->thread($over);
            foreach ($messages as [$dir, $author, $status, $hoursAgo]) {
                FbmMessage::create(['usersId' => $this->uid(), 'threadId' => $c->id, 'direction' => $dir, 'body' => 'm' . $c->id . $hoursAgo, 'author' => $author,
                    'fingerprint' => 'fp' . $c->id . $hoursAgo, 'status' => $status, 'sentAt' => $this->now()->subHours($hoursAgo), 'delete_status' => 'active']);
            }

            return $c;
        };
        $needs = ['status' => 'needs_you', 'runStatus' => 'done', 'handoffReason' => 'They want to buy.', 'trail' => $handed];
        $answered = $make($needs, [['in', null, 'read', 4], ['out', 'admin', 'sent', 1]]);
        $approvedLater = $make($needs, [['in', null, 'read', 4], ['out', 'flow', 'sent', 2]]);
        $buyerLast = $make($needs, [['out', 'admin', 'sent', 2], ['in', null, 'read', 1]]);
        $flowBefore = $make($needs, [['in', null, 'read', 5], ['out', 'flow', 'sent', 4]]);
        $failed = $make($needs, [['in', null, 'read', 4], ['out', 'admin', 'failed', 1]]);
        $archived = $make($needs + ['archivedAt' => $this->now()], [['in', null, 'read', 4], ['out', 'admin', 'sent', 1]]);
        $stopped = $make(['status' => 'open', 'runStatus' => 'stopped', 'outcome' => 'You answered'], [['in', null, 'read', 2], ['out', 'admin', 'sent', 1]]);
        $this->assertSame(3, FbmEngine::putRightAnswered($this->uid()));
        $this->assertSame(['open', 'open', 'needs_you', 'needs_you', 'needs_you', 'needs_you'],
            [$answered->fresh()->status, $approvedLater->fresh()->status, $buyerLast->fresh()->status, $flowBefore->fresh()->status, $failed->fresh()->status, $archived->fresh()->status]);
        $this->assertTrue(FbmEngine::isYours($stopped->fresh()));
        $this->assertSame(0, FbmEngine::putRightAnswered($this->uid()));
        (require base_path('database/migrations/2026_12_26_100000_fb_marketplace_answered_chats.php'))->up();
    }

    public function test_an_archived_chat_is_not_followed_any_more_until_it_is_brought_back(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->on();
        $uid = $this->uid();
        $l = $this->sold();
        $flow = $this->flow();
        $act = fn (FbmThread $t, string $a, array $more = []) => $this->actingAs($admin)->postJson(route('fb-marketplace.thread-action'), ['id' => $t->id, 'action' => $a] + $more);
        $ids = fn (array $q = []) => array_column($this->actingAs($admin)->getJson(route('fb-marketplace.inbox-data', $q))->assertOk()->json('data.threads'), 'id');
        $waiting = fn () => FbmWaiting::summary($uid, true)['count'];

        // in a flow, with a reply the flow wrote waiting to go
        $t = $this->thread(['lastFrom' => 'them', 'listingId' => $l->id, 'flowId' => $flow->id, 'runStatus' => 'active', 'stepId' => 'x', 'snippet' => 'Magkano po?']);
        $flowMsg = FbmMessage::create(['usersId' => $uid, 'threadId' => $t->id, 'direction' => 'out', 'body' => '15,000 po.', 'fingerprint' => 'fp-a', 'status' => 'queued',
            'author' => 'flow', 'dueAt' => $this->now()->addMinutes(3), 'delete_status' => 'active']);
        $b = $this->thread(['buyerName' => 'Ben Cruz', 'lastFrom' => 'them', 'snippet' => 'Hello?']);
        $this->assertSame(1, $waiting());
        $this->assertEqualsCanonicalizing([$t->id, $b->id], $ids(['show' => 'all']));

        // archived: out of its flow (its reply not sent), out of every view of the Inbox but Archived
        $act($t, 'archive')->assertOk()->assertJsonPath('data.archived', $this->now()->format('M j, Y'));
        $t->refresh();
        $this->assertNotNull($t->archivedAt);
        $this->assertSame(['stopped', 'You archived the chat'], [$t->runStatus, $t->outcome]);
        $this->assertSame('cancelled', $flowMsg->fresh()->status);
        $this->assertSame([$b->id], $ids(['show' => 'all']));
        $this->assertSame([$b->id], $ids());
        $this->assertSame([$t->id], $ids(['show' => 'archived']));
        $data = $this->actingAs($admin)->getJson(route('fb-marketplace.inbox-data', ['show' => 'archived']))->assertOk()->json('data');
        $this->assertSame([1, 1], [$data['counts']['archived'], $data['counts']['all']]);
        $this->assertNotNull($data['threads'][0]['archived']);
        // many at once (another account's chats are left alone)
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->postJson(route('fb-marketplace.threads-archive'), ['ids' => [$b->id], 'archive' => 1])->assertOk()->assertJsonPath('data.done', 0);
        $this->actingAs($admin)->postJson(route('fb-marketplace.threads-archive'), ['ids' => [], 'archive' => 1])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('fb-marketplace.threads-archive'), ['ids' => [$b->id, $t->id], 'archive' => 1])->assertOk()->assertJsonPath('data.done', 1);
        $this->assertSame([[], 0], [$ids(['show' => 'all']), $waiting()]);

        // the buyer writes again: the inbox read only notes it; no read of the chat, no flow, not waiting
        $t1 = $this->next()['task'];
        $this->assertSame('mp_inbox', $t1['type']);
        $this->report($t1['id'], true, ['threads' => [
            ['key' => $t->threadKey, 'url' => $t->threadUrl, 'name' => 'Maria Santos', 'title' => 'Rice thresher', 'snippet' => 'Andyan pa po ba?', 'unread' => true, 'role' => 'selling'],
        ]])->assertOk();
        $t->refresh();
        $this->assertSame([false, false, 'Andyan pa po ba?'], [(bool) $t->needsRead, (bool) $t->unseen, $t->snippet]);
        $this->assertNotEmpty($t->context['archivedNew'] ?? null);
        $this->assertNull($this->nextLater()['task']);
        FbmEngine::buyerWrote($t, $this->now());
        $this->assertSame('stopped', $t->fresh()->runStatus);
        $this->assertSame(0, $waiting());
        $this->assertNotNull($this->actingAs($admin)->getJson(route('fb-marketplace.thread', ['id' => $t->id]))->assertOk()->json('data.archivedNew'));

        // brought back: read again quietly (what they wrote shows, nothing is answered by itself), waiting for your answer
        $this->actingAs($admin)->postJson(route('fb-marketplace.threads-archive'), ['ids' => [$t->id], 'archive' => 0])->assertOk()
            ->assertJsonPath('data.done', 1)->assertJsonFragment(['message' => '1 chat back in your Inbox. 1 had new messages while archived: they are read again (nothing is answered by itself).']);
        $t->refresh();
        $this->assertSame([null, true, true], [$t->archivedAt, (bool) $t->needsRead, (bool) $t->importRead]);
        $read = $this->nextLater()['task'];
        $this->assertSame('mt-' . $t->id, $read['id']);
        $this->report($read['id'], true, ['messages' => [['from' => 'them', 'text' => 'Magkano po?'], ['from' => 'them', 'text' => 'Andyan pa po ba?']]])->assertOk();
        $this->assertSame(0, FbmMessage::where('threadId', $t->id)->where('direction', 'out')->whereIn('status', ['queued', 'review'])->count());
        $this->assertTrue((bool) $t->fresh()->unanswered);
        $this->assertSame(1, $waiting());
        $this->assertContains($t->id, $ids());

        // answering an archived chat brings it back too
        $act($b, 'reply', ['text' => 'Hello po!'])->assertOk()->assertJsonFragment(['success' => true]);
        $this->assertNull($b->fresh()->archivedAt);
        $this->assertStringContainsString('Back in your Inbox', $act($t, 'archive')->json('message') . $act($t, 'unarchive')->json('message'));
        $this->actingAs($admin)->get(route('fb-marketplace.inbox'))->assertOk()->assertSee('data-show="archived"', false)->assertSee('id="fbmPickMode"', false);
    }
}
