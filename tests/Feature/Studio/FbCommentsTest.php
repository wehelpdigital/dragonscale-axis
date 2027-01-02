<?php

namespace Tests\Feature\Studio;

use App\Models\FbcComment;
use App\Models\FbcInvite;
use App\Models\FbcLog;
use App\Models\FbcSetting;
use App\Models\FbfSetting;
use App\Models\StudioSetting;
use App\Models\StudioShareSetting;
use App\Models\StudioVoiceSample;
use App\Services\FbComments\FbcInvites;
use App\Services\FbComments\FbComments;
use App\Services\FbComments\FbcPace;
use App\Services\FbFriends\FbFriendPace;
use App\Services\FbFriends\FbFriends;
use App\Services\FbMarketplace\FbMarketplace;
use App\Services\Studio\StudioVoice;
use Carbon\Carbon;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/**
 * Facebook > Comments manager and Invite people (2026-12-29): the Sharer extension (1.19.0,
 * comments.js) reads Facebook's professional dashboard Comments manager and each comment's post,
 * the AI writes a Taglish reply in the owner's own way of answering, the owner approves it (or
 * changes it: kept in Studio > My writing for the AI to learn from), and the extension writes it
 * under the comment at the day's pace the AI planned; Invite people invites a few people a visit
 * and sends a few friend requests, counted in the friend finder's day.
 */
class FbCommentsTest extends StudioTestCase
{
    private string $key = '';

    private string $version = '1.19.0';

    private const POST = 'https://www.facebook.com/johntugare/posts/pfbid0abc123';

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_12_17_970000_create_fb_friend_finder.php'))->up();
        (require base_path('database/migrations/2026_12_18_200000_fb_friend_finder_batches.php'))->up();
        (require base_path('database/migrations/2026_12_20_500000_fb_friend_finder_influencers_and_friends.php'))->up();
        (require base_path('database/migrations/2026_12_29_500000_create_fb_comments_tables.php'))->up();
        $this->forgetAll();
    }

    protected function tearDown(): void
    {
        $this->forgetAll();
        parent::tearDown();
    }

    private function forgetAll(): void
    {
        FbComments::forget();
        FbFriends::forget();
        FbMarketplace::forget();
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

    private function nextLater(int $minutes = 2): array
    {
        $this->travel($minutes)->minutes();

        return $this->next();
    }

    private function report(string $id, bool $ok, array $result = [], array $error = [])
    {
        return $this->api('POST', '/report', array_filter(['taskId' => $id, 'ok' => $ok, 'result' => $result, 'error' => $error], fn ($v) => $v !== []));
    }

    private function claude(): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
    }

    private function answer($json): array
    {
        return ['content' => [['type' => 'text', 'text' => json_encode($json)]], 'stop_reason' => 'end_turn'];
    }

    /** The Comments manager on, the rules planning (the AI's plan has its own test). */
    private function on(array $values = []): void
    {
        FbComments::saveSettings($this->uid(), array_merge(['enabled' => true, 'aiPace' => false], $values));
    }

    /** Today's plan, all day long, so the tests do not depend on the random spells. */
    private function plan(array $over = []): void
    {
        $row = FbComments::row($this->uid());
        $row->forceFill(['plan' => array_merge(['date' => '2026-11-25', 'replies' => 20, 'gapMin' => 4, 'gapMax' => 15, 'perHour' => 6, 'windows' => [['from' => '08:00', 'to' => '22:00']],
            'invites' => 20, 'perVisit' => 5, 'visitGapMin' => 45, 'visitGapMax' => 150, 'friends' => 5, 'why' => 'Test day.', 'by' => 'rules'], $over), 'planDate' => '2026-11-25'])->save();
    }

    /** No read of the Comments manager in the way of the step a test looks at. */
    private function noRead(): void
    {
        FbComments::row($this->uid())->forceFill(['readAsked' => false, 'nextReadAt' => $this->now()->addHours(6), 'lastReadAt' => $this->now()])->save();
    }

    private function comment(array $over = []): FbcComment
    {
        static $n = 0;
        $n++;

        return FbcComment::create(array_merge([
            'usersId' => $this->uid(), 'commentKey' => 'c90000' . $n, 'fbCommentId' => '90000' . $n, 'commentUrl' => self::POST . '?comment_id=90000' . $n, 'postUrl' => self::POST,
            'postKey' => 'pfbid0abc123', 'postText' => 'Bagong website namin para sa farm: may booking na, may gallery pa.', 'postAuthor' => 'John Tugare',
            'authorName' => 'Maria Santos', 'authorKey' => '10000' . $n, 'text' => 'Ang ganda po! Saan po ito?', 'whenText' => '2h', 'foundAt' => $this->now(),
            'contextAt' => $this->now(), 'status' => 'review', 'draft' => 'Salamat po, Maria! Sa Batangas po ito.', 'delete_status' => 'active',
        ], $over));
    }

    // ------------------------------------------------------------------

    public function test_nothing_is_asked_of_an_old_extension_or_while_it_is_off(): void
    {
        $s = $this->paired();
        $this->assertFalse(FbComments::hasWork($s));
        $this->assertNull(FbComments::nextTask($s, $this->now())['task']);
        $this->assertFalse($this->api('GET', '/ping')->json('data.commentsEnabled'));

        $this->on();
        $this->assertTrue($this->api('GET', '/ping')->json('data.commentsEnabled'));
        $this->version = '1.18.0';
        $this->assertNull($this->next()['task']);
        $r = FbComments::nextTask($s->fresh(), $this->now());
        $this->assertNull($r['task']);
        $this->assertStringContainsString(FbComments::MIN_AGENT, $r['message']);

        // its own task ids, apart from the friend finder's (fc-) and the Marketplace's
        $this->assertTrue(FbComments::ownsTaskId('ca-1') && FbComments::ownsTaskId('cp-22') && FbComments::ownsTaskId('cr-333') && FbComments::ownsTaskId('iv-4'));
        $this->assertFalse(FbComments::ownsTaskId('fc-1') || FbComments::ownsTaskId('mi-1') || FbComments::ownsTaskId('cr-x'));
    }

    public function test_the_comments_are_read_their_post_is_read_and_the_ai_writes_a_reply_to_approve(): void
    {
        $this->paired();
        $this->on();
        $this->plan();

        // 1. the Comments manager (switching it on asked for a read)
        $t1 = $this->next()['task'];
        $this->assertSame(['ca-' . $this->uid(), 'fc_list', FbComments::MANAGER_URL, true], [$t1['id'], $t1['type'], $t1['url'], $t1['first']]);
        $this->assertNull($this->nextLater()['task'], 'a step that is going holds the others');
        $this->report($t1['id'], true, ['comments' => [
            ['id' => '1234567890', 'name' => 'Maria Santos', 'key' => '100001', 'url' => 'https://www.facebook.com/maria.santos', 'text' => 'Ang ganda po! Saan po ito?', 'when' => '2h',
                'link' => self::POST . '?comment_id=1234567890', 'postUrl' => self::POST],
            ['name' => 'John Tugare', 'text' => 'Salamat po!', 'mine' => true, 'link' => self::POST . '?comment_id=55'],
            ['name' => 'Nobody', 'text' => ''],
            ['id' => '222333444', 'name' => 'Old Friend', 'text' => 'Nice one', 'when' => '3w', 'link' => 'https://www.facebook.com/johntugare/posts/pfbid0old?comment_id=222333444'],
            ['name' => 'Spam', 'text' => 'Hi', 'link' => 'https://evil.test/x'],
        ]])->assertOk();
        $maria = FbcComment::where('fbCommentId', '1234567890')->firstOrFail();
        $this->assertSame('context', $maria->status);
        $this->assertSame('skipped', FbcComment::where('fbCommentId', '222333444')->value('status'), 'older than a week on the first read: left aside');
        $this->assertSame(0, FbcComment::where('authorName', 'John Tugare')->count(), 'your own comments are never answered');
        $this->assertSame(3, FbcComment::count());
        $this->assertNull(FbcComment::where('authorName', 'Spam')->value('commentUrl'), 'never an address outside Facebook');
        // read again: nothing twice
        FbComments::takeComments($this->uid(), [['id' => '1234567890', 'name' => 'Maria Santos', 'text' => 'Ang ganda po! Saan po ito?', 'link' => self::POST . '?comment_id=1234567890']], $this->now(), false);
        $this->assertSame(3, FbcComment::count());

        // 2. its post, with the comments around it
        $t2 = $this->nextLater()['task'];
        $this->assertSame(['cp-' . $maria->id, 'fc_thread', self::POST . '?comment_id=1234567890'], [$t2['id'], $t2['type'], $t2['url']]);
        $this->report($t2['id'], true, [
            'post' => ['text' => 'Bagong website namin para sa farm: may booking na, may gallery pa.', 'author' => 'John Tugare', 'url' => self::POST],
            'comments' => [['name' => 'Jose Cruz', 'text' => 'Galing!'], ['name' => 'Maria Santos', 'text' => 'Ang ganda po! Saan po ito?', 'id' => '1234567890']],
        ])->assertOk();
        $maria->refresh();
        $this->assertSame('drafting', $maria->status);
        $this->assertStringContainsString('Bagong website', $maria->postText);
        $this->assertCount(2, $maria->thread);

        // 3. the AI writes the reply from the post, the thread and the comment
        $this->claude();
        Http::fake(['api.anthropic.com/*' => Http::response($this->answer(['reply' => '"Salamat po, Maria! Sa Batangas po yan 😊"', 'skip' => false, 'why' => 'Thanked her and answered where.']))]);
        $out = FbComments::run($this->now());
        $this->assertSame(2, $out['drafted'], 'Maria, and the one with no address (no post to open: the AI answers from the comment)');
        $maria->refresh();
        $this->assertSame(['review', 'Salamat po, Maria! Sa Batangas po yan 😊'], [$maria->status, $maria->draft]);
        Http::assertSent(function (HttpRequest $r) {
            $body = $r->body();

            return str_contains($body, 'Bagong website') && str_contains($body, 'Saan po ito') && str_contains($body, 'Jose Cruz') && str_contains($body, 'Taglish');
        });

        // 4. To approve on the page
        $admin = $this->admin();
        $res = $this->actingAs($admin)->getJson(route('fb-comments.data', ['tab' => 'review']))->assertOk();
        $spam = FbcComment::where('authorName', 'Spam')->firstOrFail();
        $this->assertSame([$spam->id, $maria->id], array_column($res->json('data.items'), 'id'), 'the newest first');
        $this->assertSame('Salamat po, Maria! Sa Batangas po yan 😊', $res->json('data.items.1.draft'));
        $this->assertSame(self::POST . '?comment_id=1234567890', $res->json('data.items.1.commentUrl'));
        $this->assertSame(2, $res->json('data.status.counts.review'));
        $this->assertSame(2, FbComments::toApproveCount($this->uid()));
        foreach (['fb-comments.index' => 'Read my comments and write replies', 'fb-comments.invites' => 'Invite people by itself', 'fb-comments.settings' => 'What the AI should know'] as $route => $text) {
            $this->actingAs($admin)->get(route($route))->assertOk()->assertSee($text)->assertSee('Comments manager');
        }
        $this->actingAs($admin)->get(route('fb-comments.index', ['id' => $maria->id]))->assertOk();
    }

    public function test_a_changed_reply_is_kept_in_my_writing_written_by_the_extension_and_goes_to_done(): void
    {
        $this->paired();
        $this->on();
        $this->plan();
        $this->noRead();
        $c = $this->comment();
        $same = $this->comment(['authorName' => 'Jose Cruz', 'text' => 'Galing!', 'draft' => 'Salamat, Jose!']);
        $admin = $this->admin();

        // your own words: approved and kept in My writing with what they answered
        $mine = 'Uy salamat Maria! Sa Batangas po yan, punta ka minsan.';
        $res = $this->actingAs($admin)->postJson(route('fb-comments.action'), ['action' => 'approve', 'id' => $c->id, 'reply' => $mine])->assertOk();
        $this->assertStringContainsString('kept in My writing', $res->json('message'));
        $c->refresh();
        $this->assertSame(['queued', $mine, true], [$c->status, $c->reply, (bool) $c->edited]);
        $sample = StudioVoiceSample::active()->where('source', 'comment')->firstOrFail();
        $this->assertSame([$mine, $c->id, 'fbprofile'], [$sample->text, (int) $sample->sourceId, $sample->platform]);
        $this->assertStringContainsString('Post: Bagong website', $sample->context);
        $this->assertStringContainsString('Comment by Maria: Ang ganda po!', $sample->context);
        // the AI's own words approved as they are: not kept
        $this->actingAs($admin)->postJson(route('fb-comments.action'), ['action' => 'approve', 'id' => $same->id, 'reply' => '  salamat,  Jose! '])->assertOk();
        $this->assertFalse((bool) $same->fresh()->edited);
        $this->assertSame(1, StudioVoiceSample::active()->where('source', 'comment')->count());
        // what the AI reads before a reply now: your reply and what it answered; your posts' pool leaves it out
        $block = StudioVoice::commentBlock($this->uid());
        $this->assertStringContainsString($mine, $block);
        $this->assertStringContainsString('Comment by Maria', $block);

        // the extension writes it under the comment
        $t = $this->next()['task'];
        $this->assertSame(['cr-' . $c->id, 'fc_reply', $c->commentUrl, 'post', $mine, 'Maria Santos', false], [$t['id'], $t['type'], $t['url'], $t['via'], $t['reply'], $t['name'], $t['again']]);
        $this->assertSame('replying', $c->fresh()->status);
        $this->report($t['id'], true, ['state' => 'replied', 'pressed' => true, 'replyUrl' => self::POST . '?comment_id=900001&reply_comment_id=777'])->assertOk();
        $c->refresh();
        $this->assertSame('done', $c->status);
        $this->assertNotNull($c->repliedAt);
        $this->assertSame(1, FbcPace::repliesToday($this->uid(), $this->now()));
        // the next one waits the day's gap
        $row = FbComments::row($this->uid());
        $this->assertTrue($row->nextReplyAt->gte($this->now()->addMinutes(4)));
        $this->assertNull($this->nextLater()['task']);

        $done = $this->actingAs($admin)->getJson(route('fb-comments.data', ['tab' => 'done']))->assertOk();
        $this->assertSame([$c->id], array_column($done->json('data.items'), 'id'));
        $this->assertSame(1, $done->json('data.status.learned'));
        $this->assertTrue(FbcLog::where('kind', 'replied')->exists());
        // a reply that went cannot be skipped or written again
        $this->actingAs($admin)->postJson(route('fb-comments.action'), ['action' => 'skip', 'id' => $c->id])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('fb-comments.action'), ['action' => 'rewrite', 'id' => $c->id])->assertStatus(422);
    }

    public function test_the_ai_learns_how_you_answer_comments_from_your_own_replies(): void
    {
        $this->claude();
        $uid = $this->uid();
        $this->assertFalse(StudioVoice::addComment($uid, 'Ok', 1, 'Comment by Ana: Hi'), 'one word teaches nothing');
        foreach (['Uy salamat po, Ana! Punta ka minsan sa farm.', 'Hala salamat bro! Message mo lang ako for the details.', 'Thank you po, sis! Sobrang saya ko na nagustuhan mo.'] as $i => $text) {
            $this->assertTrue(StudioVoice::addComment($uid, $text, $i + 10, "Post: New website\nComment by Person{$i}: Ang ganda!"));
        }
        $this->assertFalse(StudioVoice::addComment($uid, 'Uy salamat po, Ana!  Punta ka minsan sa farm.', 20, ''), 'the same words once');
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => "1. Short, one line.\n**Calls people po, bro or sis.**\n- Invites them to message for details."]], 'stop_reason' => 'end_turn'])]);
        $notes = StudioVoice::learnComments($uid);
        $this->assertSame("- Short, one line.\n- Calls people po, bro or sis.\n- Invites them to message for details.", $notes);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->body(), 'What it answered: Post: New website') && str_contains($r->body(), 'Their reply: Hala salamat bro!'));
        $this->assertSame(3, StudioVoice::commentNotes($uid)['from']);
        $this->assertNull(StudioVoice::commentNotes($this->admin('mira@example.test')->id), 'another admin\'s notes are their own (2026-12-31)');
        $this->assertStringContainsString('How they answer comments:', StudioVoice::commentBlock($uid));
        $this->assertStringContainsString('Calls people po, bro or sis.', StudioVoice::block(null, ['fbprofile'], $uid), 'your personality goes into the posts\' writer too');
    }

    public function test_write_again_skip_back_and_approve_all(): void
    {
        $this->paired();
        $this->on();
        $this->noRead();
        $a = $this->comment();
        $b = $this->comment(['authorName' => 'Jose Cruz', 'text' => 'Galing!', 'draft' => 'Salamat, Jose!']);
        $empty = $this->comment(['authorName' => 'Ana Reyes', 'draft' => null]);
        $admin = $this->admin();
        $this->claude();
        $late = null;
        Http::fake(['api.anthropic.com/*' => function () use (&$late) {
            if ($late) {
                // you approve your own words while the AI is still writing
                FbComments::approve($late->fresh(), 'Ako na po sasagot dito, salamat!');

                return Http::response($this->answer(['reply' => 'AI words', 'skip' => false, 'why' => 'x']));
            }

            return Http::response($this->answer(['reply' => 'Salamat, Maria!', 'skip' => false, 'why' => 'Shorter.']));
        }]);

        $this->actingAs($admin)->postJson(route('fb-comments.action'), ['action' => 'rewrite', 'id' => $a->id, 'note' => 'mas maikli'])->assertOk();
        $this->assertSame(['drafting', 'mas maikli'], [$a->fresh()->status, $a->fresh()->aiNote]);
        FbComments::run($this->now());
        $this->assertSame(['review', 'Salamat, Maria!'], [$a->fresh()->status, $a->fresh()->draft]);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->body(), 'mas maikli') && str_contains($r->body(), 'Salamat po, Maria! Sa Batangas po ito.'));

        // approve every reply shown with words: the one with none stays
        $res = $this->actingAs($admin)->postJson(route('fb-comments.action'), ['action' => 'approveAll', 'ids' => [$a->id, $b->id, $empty->id]])->assertOk();
        $this->assertSame(2, $res->json('data.approved'));
        $this->assertSame(['queued', 'queued', 'review'], [$a->fresh()->status, $b->fresh()->status, $empty->fresh()->status]);
        $this->assertSame(0, StudioVoiceSample::where('source', 'comment')->count(), 'the AI\'s words as they are: nothing to learn');

        $this->actingAs($admin)->postJson(route('fb-comments.action'), ['action' => 'back', 'id' => $b->id])->assertOk();
        $this->assertSame(['review', 'Salamat, Jose!'], [$b->fresh()->status, $b->fresh()->draft]);
        $this->actingAs($admin)->postJson(route('fb-comments.action'), ['action' => 'skip', 'id' => $b->id])->assertOk();
        $this->assertSame('skipped', $b->fresh()->status);
        $this->assertSame(1, $this->actingAs($admin)->getJson(route('fb-comments.data', ['tab' => 'skipped']))->json('data.status.counts.skipped'));
        $this->actingAs($admin)->postJson(route('fb-comments.action'), ['action' => 'approve', 'id' => $empty->id, 'reply' => ''])->assertStatus(422);
        // a reply approved while the AI was still writing stays yours
        $late = $this->comment(['status' => 'drafting', 'draft' => null, 'authorName' => 'Late One']);
        FbComments::run($this->now());
        $this->assertSame(['queued', 'Ako na po sasagot dito, salamat!', null], [$late->fresh()->status, $late->fresh()->reply, $late->fresh()->draft]);
        // the search finds names and words
        $found = $this->actingAs($admin)->getJson(route('fb-comments.data', ['tab' => 'queued', 'q' => 'Late']))->assertOk();
        $this->assertSame([$late->id], array_column($found->json('data.items'), 'id'));
    }

    public function test_a_reply_not_found_under_its_post_is_tried_from_the_manager_and_a_pressed_send_is_never_sent_again(): void
    {
        $this->paired();
        $this->on();
        $this->plan();
        $this->noRead();
        $c = $this->comment(['status' => 'queued', 'reply' => 'Salamat po, Maria!', 'approvedAt' => $this->now()]);

        $t = $this->next()['task'];
        $this->assertSame(['cr-' . $c->id, 'post'], [$t['id'], $t['via']]);
        $this->report($t['id'], false, [], ['code' => 'not_found', 'message' => 'The comment was not found on its post.'])->assertOk();
        $c->refresh();
        $this->assertSame(['queued', 'manager'], [$c->status, $c->replyVia]);

        $this->travel(16)->minutes();
        $t = $this->next()['task'];
        $this->assertSame(['cr-' . $c->id, FbComments::MANAGER_URL, 'manager', true], [$t['id'], $t['url'], $t['via'], $t['again']]);
        // Send was pressed, then something went wrong: it may be there, so never again by itself
        $this->report($t['id'], false, ['pressed' => true], ['code' => 'type_failed', 'message' => 'The reply box closed.'])->assertOk();
        $c->refresh();
        $this->assertSame('unsure', $c->status);
        $this->assertStringContainsString('Send had been pressed', $c->lastError);
        $this->assertNull($this->nextLater(20)['task']);
        $this->actingAs($this->admin())->postJson(route('fb-comments.action'), ['action' => 'there', 'id' => $c->id])->assertOk();
        $this->assertSame('done', $c->fresh()->status);

        // a step handed out and never reported may have gone too
        $stale = $this->comment(['status' => 'replying', 'reply' => 'Hello!', 'stepAt' => $this->now()->subMinutes(FbComments::STEP_MINUTES + 1)]);
        FbComments::expireStale($this->uid(), $this->now());
        $this->assertSame('unsure', $stale->fresh()->status);
        // Try again: it goes once more (the extension looks for it under the comment first)
        $this->actingAs($this->admin())->postJson(route('fb-comments.action'), ['action' => 'retry', 'id' => $stale->id])->assertOk();
        $this->assertSame('queued', $stale->fresh()->status);
    }

    public function test_the_pace_keeps_the_numbers_and_a_limit_from_facebook_pauses_everything(): void
    {
        $s = $this->paired();
        $this->on(['repliesPerDay' => 10, 'gapMin' => 5, 'gapMax' => 6, 'perHour' => 2]);
        $this->plan(['replies' => 2, 'gapMin' => 5, 'gapMax' => 6, 'perHour' => 2]);
        $this->noRead();
        foreach (range(1, 3) as $i) {
            $this->comment(['status' => 'queued', 'reply' => 'Salamat ' . $i, 'approvedAt' => $this->now()->addSeconds($i), 'authorName' => 'Person ' . $i]);
        }

        $t1 = $this->next()['task'];
        $this->report($t1['id'], true, ['state' => 'replied'])->assertOk();
        $gapUntil = FbComments::row($this->uid())->nextReplyAt;
        $this->assertTrue($gapUntil->gte($this->now()->addMinutes(5)) && $gapUntil->lte($this->now()->addMinutes(41)));
        $r = FbComments::nextTask($s->fresh(), $this->now()->addMinutes(2));
        $this->assertNull($r['task']);
        $this->assertStringContainsString('Next reply around', $r['message']);

        $this->travelTo($gapUntil->copy()->addMinute());
        $t2 = $this->next()['task'];
        $this->assertNotSame($t1['id'], $t2['id']);
        $this->report($t2['id'], true, ['state' => 'replied'])->assertOk();
        $this->travel(50)->minutes();
        $r = FbComments::nextTask($s->fresh(), $this->now());
        $this->assertNull($r['task']);
        $this->assertStringContainsString('2 replies are done', $r['message']);

        // the rules' plan: slower the first days, inside the hours
        $c = FbComments::settings($this->uid());
        $rules = FbcPace::rules($this->uid(), array_merge($c, ['repliesPerDay' => 30]), Carbon::parse('2026-11-26 07:00', 'Asia/Manila'));
        $this->assertLessThanOrEqual(12, $rules['replies'], 'the first days: 40% of 30');
        $this->assertSame('rules', $rules['by']);
        // whatever a plan says stays inside the settings and the hard limits
        $p = FbcPace::clamp(['replies' => 500, 'perHour' => 99, 'gapMin' => 0, 'gapMax' => 1, 'invites' => 900, 'perVisit' => 40, 'visitGapMin' => 1, 'friends' => 99,
            'windows' => [['from' => '03:00', 'to' => '23:59'], ['from' => 'bad', 'to' => '10:00']], 'by' => 'ai'], $c, $this->now(), $this->uid());
        $this->assertSame([10, 2, 5, 25, 5, FbcPace::VISIT_GAP_MIN, 5], [$p['replies'], $p['perHour'], $p['gapMin'], $p['invites'], $p['perVisit'], $p['visitGapMin'], $p['friends']]);
        $this->assertSame([['from' => '08:00', 'to' => '22:00']], $p['windows']);

        // Facebook's limit message: nothing for two to four days
        $this->plan(['replies' => 20]);
        $t3 = $this->nextLater(30)['task'];
        $this->assertSame('fc_reply', $t3['type']);
        $this->report($t3['id'], false, [], ['code' => 'fb_limit', 'message' => 'You can\'t use this feature right now'])->assertOk();
        $row = FbComments::row($this->uid());
        $this->assertTrue($row->pausedUntil->gte($this->now()->addHours(48)) && $row->pausedUntil->lte($this->now()->addHours(96)));
        $this->assertSame('queued', FbcComment::find((int) substr($t3['id'], 3))->status, 'it goes once the pause is over');
        $held = FbComments::nextTask($s->fresh(), $this->now()->addHour());
        $this->assertTrue(! empty($held['held']) && str_contains($held['message'], 'paused until'));
        $this->assertTrue(FbcLog::where('kind', 'limit')->exists());
    }

    public function test_the_ai_plans_the_day_from_the_week_and_stays_under_the_ceilings(): void
    {
        $this->paired();
        $this->on(['aiPace' => true, 'invites' => true]);
        $this->claude();
        Http::fake(['api.anthropic.com/*' => Http::response($this->answer(['replies' => 200, 'gapMin' => 1, 'gapMax' => 3, 'perHour' => 50,
            'windows' => [['from' => '06:00', 'to' => '09:30'], ['from' => '12:00', 'to' => '13:00'], ['from' => '19:00', 'to' => '23:30']],
            'invites' => 300, 'perVisit' => 50, 'visitGapMin' => 5, 'visitGapMax' => 10, 'friends' => 99, 'why' => 'A lighter day after a busy one.']))]);

        $this->assertSame(1, FbComments::run($this->now())['planned']);
        $plan = FbcPace::today(FbComments::row($this->uid()), FbComments::settings($this->uid()), $this->now());
        $this->assertSame('ai', $plan['by']);
        // the first days: at most 40% of the day's replies
        $this->assertSame([12, 6, 4, 25, 5, FbcPace::VISIT_GAP_MIN, 5], [$plan['replies'], $plan['perHour'], $plan['gapMin'], $plan['invites'], $plan['perVisit'], $plan['visitGapMin'], $plan['friends']]);
        $this->assertSame([['from' => '08:00', 'to' => '09:30'], ['from' => '12:00', 'to' => '13:00'], ['from' => '19:00', 'to' => '22:00']], $plan['windows']);
        $this->assertSame('A lighter day after a busy one.', $plan['why']);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->body(), 'What the account did the last seven days') && str_contains($r->body(), 'groupShares'));
        // once a day
        $this->assertSame(0, FbComments::run($this->now()->addMinutes(5))['planned']);
        Http::assertSentCount(1);
        $this->actingAs($this->admin())->getJson(route('fb-comments.data'))->assertOk()->assertJsonPath('data.status.plan.by', 'ai');
    }

    public function test_the_ai_reads_the_page_words_when_no_comment_could_be_picked_out(): void
    {
        $this->paired();
        $this->on();
        $this->plan();
        $t = $this->next()['task'];
        $words = "Comments manager\nAll comments\nMaria Santos\nAng ganda po ng website!\n2h\nReply\nJose Cruz\nMagkano po ang booking?\n5h\nReply\nSee more";
        $this->report($t['id'], true, ['comments' => [], 'words' => $words])->assertOk();
        $this->assertSame($words, FbComments::row($this->uid())->values['pageWords']);

        $this->claude();
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->answer([['name' => 'Maria Santos', 'text' => 'Ang ganda po ng website!', 'when' => '2h'], ['name' => 'Jose Cruz', 'text' => 'Magkano po ang booking?', 'when' => '5h'],
                ['name' => 'Made Up', 'text' => 'Words that are not on the page']]))
            ->push($this->answer(['reply' => 'Salamat po!', 'skip' => false, 'why' => 'x']))
            ->push($this->answer(['reply' => 'Message ko po kayo for the rates!', 'skip' => false, 'why' => 'x']))]);
        $out = FbComments::run($this->now());
        $this->assertSame(2, $out['read']);
        $this->assertSame(['Jose Cruz', 'Maria Santos'], FbcComment::orderBy('authorName')->pluck('authorName')->all(), 'only words the page shows');
        // no address: no post to open, and the reply goes from the Comments manager itself
        $this->assertSame(2, $out['drafted']);
        $this->assertArrayNotHasKey('pageWords', (array) FbComments::row($this->uid())->values);
        $jose = FbcComment::where('authorName', 'Jose Cruz')->first();
        FbComments::approve($jose, (string) $jose->draft);
        $this->noRead();
        $r = $this->nextLater()['task'];
        $this->assertSame(['cr-' . $jose->id, FbComments::MANAGER_URL, 'manager', 'Magkano po ang booking?'], [$r['id'], $r['url'], $r['via'], $r['words']]);
    }

    public function test_a_comment_is_kept_once_however_a_read_writes_it_and_an_old_one_seen_late_stays_aside(): void
    {
        // 2027-01-01, the user: "in comments manager it repeatedly gets comments that are already old or already set as ignored"
        $this->paired();
        $this->on();
        $this->plan();
        $uid = $this->uid();
        $t1 = $this->next()['task'];
        $this->report($t1['id'], true, ['comments' => [
            ['id' => '1234567890', 'name' => 'Maria Santos', 'key' => '100001', 'text' => 'Ang ganda po! Saan po ito? Gusto ko pong pumunta diyan', 'when' => '2h',
                'link' => self::POST . '?comment_id=1234567890'],
            ['name' => 'Old Friend', 'text' => 'Nice one', 'when' => '3w', 'link' => self::POST . '?comment_id=222333444'],
            // the newer links: the comment's id in base64 ("comment:<post>_<comment>")
            ['name' => 'Jose Cruz', 'key' => '100002', 'text' => 'Magkano po ang booking?', 'when' => '1h', 'link' => self::POST . '?comment_id=' . urlencode(base64_encode('comment:111_5550001'))],
        ]])->assertOk();
        $maria = FbcComment::where('authorName', 'Maria Santos')->firstOrFail();
        $this->assertSame(['5550001', '222333444'], [FbcComment::where('authorName', 'Jose Cruz')->value('fbCommentId'), FbcComment::where('authorName', 'Old Friend')->value('fbCommentId')],
            'its own id, however its link writes it');
        $this->assertSame('skipped', FbcComment::where('authorName', 'Old Friend')->value('status'), 'older than a week on the first read');
        FbComments::skip($maria);
        $this->assertSame(3, FbcComment::count());

        // later reads write the same comments other ways: none of them comes back to To approve
        $this->travel(50)->minutes();
        FbComments::takeComments($uid, [
            // another address for its post, the id in the newer base64 form (no "=" at the end), the words cut short by "See more"
            ['name' => 'Maria Santos', 'key' => '100001', 'text' => 'Ang ganda po! Saan po ito? Gusto ko… See more', 'when' => '3h',
                'link' => 'https://www.facebook.com/permalink.php?story_fbid=99&id=1&comment_id=' . rtrim(base64_encode('comment:999_1234567890'), '=')],
            // the AI reading the page's words: no address, no link, the name as the page shows it
            ['name' => 'maria santos', 'text' => 'Ang ganda po!  Saan po ito? Gusto ko pong pumunta diyan', 'when' => '3h'],
            // its post's id and its own
            ['id' => '111_5550001', 'name' => 'Jose Cruz', 'text' => 'Magkano po ang booking?', 'when' => '2h'],
            ['name' => 'Old Friend', 'text' => 'Nice one', 'when' => '3w'],
        ], $this->now(), false, $this->now()->subMinutes(50));
        $this->assertSame(3, FbcComment::count(), 'nothing twice');
        $this->assertSame(['skipped', 'skipped', 'context'], [$maria->fresh()->status, FbcComment::where('authorName', 'Old Friend')->value('status'), FbcComment::where('authorName', 'Jose Cruz')->value('status')]);
        $this->assertSame(0, FbComments::toApproveCount($uid));

        // new here but older than the read before (and a day): left aside; a new one comes in; the same words by the same person
        // in another comment (its own id) are a comment of their own
        $taken = FbComments::takeComments($uid, [
            ['id' => '777000111', 'name' => 'Late Comer', 'text' => 'Nakita ko lang po ito', 'when' => '5d', 'link' => self::POST . '?comment_id=777000111'],
            ['id' => '777000112', 'name' => 'New Person', 'text' => 'Ang galing!', 'when' => '20m', 'link' => self::POST . '?comment_id=777000112'],
            ['id' => '1234567891', 'name' => 'Maria Santos', 'key' => '100001', 'text' => 'Ang ganda po! Saan po ito? Gusto ko pong pumunta diyan', 'when' => '5m',
                'link' => self::POST . '?comment_id=1234567891'],
        ], $this->now(), false, $this->now()->subMinutes(45));
        $this->assertSame(['new' => 2, 'aside' => 1], $taken);
        $late = FbcComment::where('authorName', 'Late Comer')->firstOrFail();
        $this->assertSame('skipped', $late->status);
        $this->assertStringContainsString('Already old when it was first seen (5d)', (string) $late->lastError);
        $this->assertSame(2, FbcComment::where('authorName', 'Maria Santos')->count());

        // a few words by the same person under two posts are two comments; read again without their post, they are one of them
        $thanks = fn (string $post) => ['name' => 'Lito Reyes', 'key' => '100009', 'text' => 'Salamat po!', 'when' => '10m', 'postUrl' => 'https://www.facebook.com/permalink.php?story_fbid=' . $post . '&id=1'];
        FbComments::takeComments($uid, [$thanks('801'), $thanks('802')], $this->now(), false, $this->now()->subMinutes(30));
        $this->assertSame(2, FbcComment::where('authorName', 'Lito Reyes')->count());
        FbComments::takeComments($uid, [['name' => 'Lito Reyes', 'text' => 'Salamat po', 'when' => '12m']], $this->now(), false, $this->now()->subMinutes(30));
        $this->assertSame(2, FbcComment::where('authorName', 'Lito Reyes')->count());

        // the AI reading the page's words keeps the read before too
        $this->travel(60)->minutes();
        $this->report('ca-' . $uid, true, ['comments' => [], 'words' => "Maria Santos\nAng ganda po! Saan po ito? Gusto ko pong pumunta diyan\n4h"])->assertOk();
        $this->assertNotEmpty(FbComments::row($uid)->values['pageWordsSince'] ?? null);

        // how old a comment seen for the first time may be
        $now = $this->now();
        $this->assertEquals(168.0, FbComments::oldHours(true, null, $now));
        $this->assertEquals(48.0, FbComments::oldHours(false, $now->copy()->subHour(), $now));
        $this->assertEquals(72.0, FbComments::oldHours(false, $now->copy()->subHours(48), $now));
        $this->assertEquals(168.0, FbComments::oldHours(false, $now->copy()->subDays(30), $now));
        foreach (['1234' => '1234', '987_1234' => '1234', base64_encode('comment:987_1234') => '1234', rtrim(strtr(base64_encode('comment:999_88888'), '+/', '-_'), '=') => '88888',
            'Y29tbWVudA' => null, 'x' => null, '12' => null] as $raw => $want) {
            $this->assertSame($want, FbComments::commentIdOf((string) $raw), (string) $raw);
        }
    }

    public function test_the_migration_takes_out_repeated_comments_and_leaves_old_ones_aside(): void
    {
        $uid = $this->uid();
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));
        $first = $this->now()->subDays(10);
        $later = $first->copy()->addDays(3);
        $make = fn (array $over) => FbcComment::create(array_merge(['usersId' => $uid, 'postUrl' => self::POST, 'whenText' => '2h', 'foundAt' => $first, 'status' => 'review',
            'delete_status' => 'active'], $over));
        // the first read: one you left aside, and one you brought back
        $a = $make(['commentKey' => 'c1234001', 'fbCommentId' => '1234001', 'authorName' => 'Maria Santos', 'authorKey' => '100001', 'text' => 'Ang ganda po! Saan po ito?', 'status' => 'skipped', 'skippedAt' => $first]);
        $back = $make(['commentKey' => 'c1234009', 'fbCommentId' => '1234009', 'authorName' => 'Brought Back', 'text' => 'Matagal na ito', 'whenText' => '3w']);
        // later reads: hers again, by the newer link and as the AI read her
        $b = $make(['commentKey' => 'hb', 'commentUrl' => self::POST . '?comment_id=' . urlencode(base64_encode('comment:999_1234001')), 'authorName' => 'Maria Santos', 'authorKey' => '100001',
            'text' => 'Ang ganda po! Saan po ito?', 'foundAt' => $later]);
        $c = $make(['commentKey' => 'hc', 'authorName' => 'Maria Santos', 'text' => 'Ang ganda po! Saan po ito?', 'foundAt' => $later, 'status' => 'drafting']);
        // replied to, then kept again with its post's id in front
        $d = $make(['commentKey' => 'c5555001', 'fbCommentId' => '5555001', 'authorName' => 'Jose Cruz', 'text' => 'Magkano po?', 'status' => 'done', 'reply' => 'Message ko po kayo!', 'foundAt' => $later]);
        $e = $make(['commentKey' => 'c77_5555001', 'fbCommentId' => '77_5555001', 'authorName' => 'Jose Cruz', 'text' => 'Magkano po?', 'foundAt' => $later->copy()->addHour()]);
        // three weeks old when it was first seen; a new one; someone else with the same words
        $old = $make(['commentKey' => 'c8888001', 'fbCommentId' => '8888001', 'authorName' => 'Late Comer', 'text' => 'Nakita ko lang', 'whenText' => '3w', 'foundAt' => $later]);
        $fresh = $make(['commentKey' => 'c8888002', 'fbCommentId' => '8888002', 'authorName' => 'New Person', 'text' => 'Galing!', 'foundAt' => $later]);
        $other = $make(['commentKey' => 'c8888003', 'fbCommentId' => '8888003', 'authorName' => 'Ana Reyes', 'text' => 'Ang ganda po! Saan po ito?', 'foundAt' => $later]);

        (require base_path('database/migrations/2027_01_01_100000_fb_comments_and_marketplace_repeats.php'))->up();

        $state = fn (FbcComment $x) => [$x->fresh()->delete_status, $x->fresh()->status];
        $this->assertSame(['active', 'skipped'], $state($a), 'the one you left aside stays');
        $this->assertSame([['deleted', 'review'], ['deleted', 'drafting']], [$state($b), $state($c)], 'its copies go');
        $this->assertSame('1234001', $b->fresh()->fbCommentId);
        $this->assertSame([['active', 'done'], ['deleted', 'review'], '5555001'], [$state($d), $state($e), $e->fresh()->fbCommentId]);
        $this->assertSame(['active', 'skipped'], $state($old));
        $this->assertStringContainsString('Already old when it was first seen (3w)', (string) $old->fresh()->lastError);
        $this->assertSame([['active', 'review'], ['active', 'review'], ['active', 'review']], [$state($fresh), $state($other), $state($back)]);
        $this->assertSame(3, FbcLog::where('usersId', $uid)->where('message', 'like', '%kept twice%')->count());
        // once is enough
        $this->assertSame(['ids' => 0, 'repeats' => 0, 'old' => 0], FbComments::tidy($uid, $this->now()));
    }

    public function test_invite_people_invites_a_few_and_its_friend_requests_count_in_the_friend_finders_day(): void
    {
        $s = $this->paired();
        FbComments::saveSettings($this->uid(), ['invites' => true, 'aiPace' => false, 'perVisit' => 4, 'friendsPerDay' => 3]);
        $this->plan(['invites' => 10, 'perVisit' => 4, 'friends' => 3]);

        $t = $this->next()['task'];
        $this->assertSame(['iv-' . $this->uid(), 'fi_invite', FbcInvites::URL, 4, FbcInvites::FRIENDS_PER_VISIT], [$t['id'], $t['type'], $t['url'], $t['max'], $t['friends']]);
        $this->report($t['id'], true, ['items' => [
            ['key' => '501', 'name' => 'Ana Reyes', 'url' => 'https://www.facebook.com/ana', 'kind' => 'invite', 'state' => 'done'],
            ['key' => '502', 'name' => 'Ben Lim', 'kind' => 'invite', 'state' => 'done'],
            ['key' => '503', 'name' => 'Carla Go', 'kind' => 'invite', 'state' => 'done'],
            ['key' => '504', 'name' => 'Dan Uy', 'kind' => 'invite', 'state' => 'already'],
            ['key' => '505', 'name' => 'Ella Tan', 'kind' => 'friend', 'state' => 'done'],
            ['key' => '506', 'name' => 'Fe Sy', 'kind' => 'friend', 'state' => 'done'],
        ]])->assertOk();
        $this->assertSame(6, FbcInvite::count());
        $this->assertSame(3, FbcPace::invitesToday($this->uid(), $this->now()));
        $this->assertSame(2, FbFriendPace::sentToday($this->uid(), $this->now()), 'the friend finder counts them in its day');
        $row = FbComments::row($this->uid());
        $this->assertTrue($row->nextInviteAt->gte($this->now()->addMinutes(45)));
        $this->assertNull($this->nextLater()['task'], 'the next visit waits the day\'s gap');

        $c = FbComments::settings($this->uid());
        $plan = FbcPace::today($row, $c, $this->now());
        $this->assertSame(1, FbcInvites::friendsLeft($this->uid(), $c, $plan, $this->now()));
        // the people asked before are not asked again
        $this->travel(3)->hours();
        $t2 = $this->next()['task'];
        $this->assertSame('fi_invite', $t2['type']);
        $this->assertEqualsCanonicalizing(['501', '502', '503', '504', '505', '506'], $t2['skip']);
        // a limit the friend finder saw stops the friend requests here too
        FbfSetting::updateOrCreate(['usersId' => $this->uid()], ['pausedUntil' => $this->now()->addDay(), 'delete_status' => 'active']);
        $this->assertSame(0, FbcInvites::friendsLeft($this->uid(), $c, $plan, $this->now()));

        $res = $this->actingAs($this->admin())->getJson(route('fb-comments.invites-data'))->assertOk();
        $this->assertSame(['invitesToday' => 3, 'friendsToday' => 2, 'invites' => 3, 'friends' => 2], $res->json('data.numbers'));
        $this->assertCount(6, $res->json('data.people'));
        $this->assertTrue($res->json('data.status.invites'));
    }

    public function test_settings_are_checked_and_saved(): void
    {
        $this->paired();
        $admin = $this->admin();
        $good = ['dayStart' => 9, 'dayEnd' => 21, 'readEvery' => 60, 'repliesPerDay' => 20, 'gapMin' => 5, 'gapMax' => 20, 'perHour' => 4, 'about' => 'I build websites.',
            'invitesPerDay' => 15, 'perVisit' => 3, 'friendsPerDay' => 2, 'aiPace' => 1, 'addFriends' => 0];
        $this->actingAs($admin)->postJson(route('fb-comments.settings-save'), array_merge($good, ['repliesPerDay' => 999]))->assertStatus(422);
        $this->actingAs($admin)->postJson(route('fb-comments.settings-save'), array_merge($good, ['gapMax' => 5]))->assertStatus(422);
        $this->actingAs($admin)->postJson(route('fb-comments.settings-save'), array_merge($good, ['dayEnd' => 10]))->assertStatus(422);
        $this->actingAs($admin)->postJson(route('fb-comments.settings-save'), $good)->assertOk();
        $c = FbComments::settings($this->uid());
        $this->assertSame([9, 21, 20, 4, 'I build websites.', false, true], [$c['dayStart'], $c['dayEnd'], $c['repliesPerDay'], $c['perHour'], $c['about'], $c['addFriends'], $c['aiPace']]);
        $this->assertFalse($c['enabled'], 'saving the numbers never switches it on');
        $this->actingAs($admin)->postJson(route('fb-comments.action'), ['action' => 'switch', 'what' => 'enabled', 'on' => 1])->assertOk()->assertJsonPath('data.status.enabled', true);
        $this->assertTrue((bool) FbcSetting::where('usersId', $this->uid())->value('readAsked'));
        $this->actingAs($admin)->get(route('fb-comments.settings'))->assertOk()->assertSee('I build websites.');
    }
}
