<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinComment;
use App\Models\LinkedinPost;
use App\Models\LinkedinReplyRule;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinReplyEngine;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * LinkedIn > Comments as a comments manager (2026-12-31, the owner: "in FB we have comments manager,
 * we want the same for LinkedIn so that you can check comments, and auto write comments based on the
 * comment thread and approve it to post").
 *
 * A comment no rule answers waits as "The AI is writing" (drafting) with the conversation around it
 * (thread); linkedin:run has the AI read the post, the other comments and the comment it answers, and
 * the reply waits in To approve (held) for the admin: approve, change, write again with a note, skip,
 * or approve every reply shown. The AI may advise skipping one (spam, a bot).
 */
class LinkedinCommentsManagerTest extends LinkedinTestCase
{
    private function ai(): LinkedinSetting
    {
        return $this->settings(['outreachEnabled' => false, 'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'aiVoice' => 'Agri-tech founder who writes plainly.']);
    }

    /** The AI's answers, in turn (one answer: the same every time). */
    private function claude(string ...$texts): void
    {
        if (count($texts) === 1) {
            Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => $texts[0]]]])]);

            return;
        }
        $seq = Http::sequence();
        foreach ($texts as $text) {
            $seq->push(['content' => [['type' => 'text', 'text' => $text]]]);
        }
        Http::fake(['api.anthropic.com/*' => $seq]);
    }

    private function myPost(): LinkedinPost
    {
        return LinkedinPost::create(['usersId' => $this->admin()->id, 'source' => 'linkedin', 'body' => 'Three things I learned planting rice with drones this year.',
            'status' => 'published', 'publishedAt' => LinkedinSetting::now()->subDay(), 'activityUrn' => 'urn:li:activity:555', 'autoReply' => true, 'delete_status' => 'active']);
    }

    /** Ana asks, the admin answers her, Ben replies in her thread, Cy comments on his own. */
    private function conversation(): array
    {
        return [
            ['commentUrn' => 'urn:li:comment:(urn:li:activity:555,1)', 'authorProfileId' => 'ACoAAAana0000001', 'authorName' => 'Ana Lim', 'text' => 'How many hectares can one drone cover in a day?'],
            ['commentUrn' => 'urn:li:comment:(urn:li:activity:555,2)', 'parentUrn' => 'urn:li:comment:(urn:li:activity:555,1)', 'authorProfileId' => 'ACoAAMeMeMeMeMe1',
                'authorName' => 'Test Admin', 'text' => 'About 10 to 15, Ana.', 'isMine' => true],
            ['commentUrn' => 'urn:li:comment:(urn:li:activity:555,3)', 'parentUrn' => 'urn:li:comment:(urn:li:activity:555,1)', 'authorProfileId' => 'ACoAAAben0000002',
                'authorName' => 'Ben Tan', 'text' => 'Same question here, and what about hilly fields?'],
            ['commentUrn' => 'urn:li:comment:(urn:li:activity:555,4)', 'authorProfileId' => 'ACoAAAcyy0000003', 'authorName' => 'Cy Reyes', 'text' => 'Great post!'],
        ];
    }

    public function test_the_ai_writes_a_reply_for_the_conversation_and_it_waits_for_approval(): void
    {
        $s = $this->ai();
        $post = $this->myPost();
        (new LinkedinReplyEngine($s))->ingest($post, $this->conversation());

        $ben = LinkedinComment::where('authorName', 'Ben Tan')->firstOrFail();
        $this->assertSame('drafting', $ben->status, 'no rule answers it: the AI writes one for the admin');
        $this->assertSame(3, LinkedinComment::count(), 'my own reply is not kept as a comment');
        $this->assertSame(['Ana Lim', true], [$ben->thread[0]['name'], $ben->thread[0]['answers']], 'the comment it answers comes first');
        $this->assertTrue(collect($ben->thread)->contains(fn ($x) => $x['mine'] && $x['text'] === 'About 10 to 15, Ana.'), 'my own reply is in its thread');
        $this->assertFalse(collect($ben->thread)->contains(fn ($x) => $x['text'] === 'Same question here, and what about hilly fields?'), 'itself left out');

        $data = $this->actingAs($this->admin())->getJson(route('linkedin-comments.data'))->assertOk()->json('data');
        $this->assertSame(3, $data['counts']['review'], 'To approve holds the ones the AI is writing');
        $this->assertTrue($data['aiAll']);

        $this->claude('{"reply": "Good question, Ben! Hilly fields are slower, about 6 to 8 a day. Send me a message and I can share how we plan those.", "skip": false, "why": "answered his question on hilly fields"}');
        $this->artisan('linkedin:run')->assertSuccessful();

        $ben->refresh();
        $this->assertSame('held', $ben->status);
        $this->assertStringStartsWith('Good question, Ben!', $ben->replyText);
        $this->assertSame($ben->replyText, $ben->aiDraft);
        $this->assertSame('answered his question on hilly fields', $ben->aiWhy);
        $this->assertSame('Written by the AI: check it, then approve', $ben->statusNote);
        Http::assertSent(fn (Request $r) => str_contains($r['messages'][0]['content'], "THE COMMENT IT ANSWERS (in the same thread):\nAna Lim: How many hectares")
            && str_contains($r['messages'][0]['content'], '- YOU (the owner) (a reply): About 10 to 15, Ana.')
            && str_contains($r['messages'][0]['content'], 'THE POST:' . "\n" . 'Three things I learned')
            && str_contains($r['system'], 'Agri-tech founder'));

        $card = collect($this->actingAs($this->admin())->getJson(route('linkedin-comments.data'))->json('data.comments'))->firstWhere('id', $ben->id);
        $this->assertTrue($card['aiWritten']);
        $this->assertSame('Ana Lim', $card['thread'][0]['name']);

        $this->actingAs($this->admin())->postJson(route('linkedin-comments.action'), ['id' => $ben->id, 'action' => 'approve', 'replyText' => $ben->replyText])
            ->assertOk()->assertJsonPath('data.learned', false);
        $this->assertSame(['queued', 'Approved by you'], [$ben->fresh()->status, $ben->fresh()->statusNote]);
    }

    public function test_the_ai_may_advise_skipping_and_writes_again_with_a_note(): void
    {
        $s = $this->ai();
        $post = $this->myPost();
        (new LinkedinReplyEngine($s))->ingest($post, [['commentUrn' => 'urn:li:comment:(urn:li:activity:555,9)', 'authorProfileId' => 'ACoAAAbot0000009', 'authorName' => 'Crypto Deals', 'text' => 'DM me for 10x returns!!!']]);
        $this->claude('{"reply": "Thanks for stopping by.", "skip": true, "why": "an ad for something else"}', '{"reply": "Not for me, thanks.", "skip": true, "why": "spam"}');
        $this->artisan('linkedin:run')->assertSuccessful();

        $c = LinkedinComment::firstOrFail();
        $this->assertSame(['held', true, 'an ad for something else', 'The AI advises skipping this one'], [$c->status, $c->aiSkip, $c->aiWhy, $c->statusNote]);

        $this->actingAs($this->admin())->postJson(route('linkedin-comments.action'), ['id' => $c->id, 'action' => 'draft', 'note' => 'Shorter, and polite'])
            ->assertOk()->assertJsonPath('data.skip', true)->assertJsonPath('data.text', 'Not for me, thanks.');
        Http::assertSent(fn (Request $r) => str_contains($r['messages'][0]['content'], 'MY NOTE FOR THIS REPLY (follow it): Shorter, and polite')
            && str_contains($r['messages'][0]['content'], 'The reply written before (write a new one): Thanks for stopping by.'));
        $this->assertSame(['Not for me, thanks.', 'Shorter, and polite'], [$c->fresh()->replyText, $c->fresh()->aiNote]);

        $this->actingAs($this->admin())->postJson(route('linkedin-comments.action'), ['id' => $c->id, 'action' => 'skip'])->assertOk();
        $this->assertSame('skipped', $c->fresh()->status);
    }

    public function test_a_rule_that_sends_by_itself_holds_a_comment_the_ai_would_skip(): void
    {
        $s = $this->ai();
        LinkedinReplyRule::create(['usersId' => $this->admin()->id, 'name' => 'Everyone', 'isActive' => true, 'priority' => 1, 'matchType' => 'any',
            'replyMode' => 'ai', 'aiInstructions' => 'Thank them.', 'approval' => 'auto', 'likeComment' => false, 'delete_status' => 'active']);
        (new LinkedinReplyEngine($s))->ingest($this->myPost(), [['commentUrn' => 'urn:li:comment:(urn:li:activity:555,7)', 'authorProfileId' => 'ACoAAAbot0000007', 'authorName' => 'Loans Now', 'text' => 'Fast loans, click my profile']]);
        $this->assertSame('queued', LinkedinComment::firstOrFail()->status);

        $this->claude('{"reply": "Thanks.", "skip": true, "why": "spam"}');
        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertSame(['held', 'The AI advises skipping this one: approve it or skip it'], [LinkedinComment::first()->status, LinkedinComment::first()->statusNote]);
    }

    public function test_approve_every_reply_shown_and_the_switch(): void
    {
        $s = $this->ai();
        $post = $this->myPost();
        $make = fn (int $n, ?string $reply) => LinkedinComment::create(['usersId' => $this->admin()->id, 'postId' => $post->id, 'commentUrn' => 'urn:li:comment:(urn:li:activity:555,' . $n . ')',
            'authorName' => 'Person ' . $n, 'body' => 'Nice one', 'status' => 'held', 'replyText' => $reply, 'delete_status' => 'active']);
        $a = $make(1, 'Thank you!');
        $b = $make(2, 'Salamat po!');
        $c = $make(3, null);

        $this->actingAs($this->admin())->postJson(route('linkedin-comments.action'), ['action' => 'approve_all', 'ids' => [$a->id, $b->id, $c->id]])->assertOk()
            ->assertJsonPath('data.approved', 2)
            ->assertJsonPath('message', '2 replies are queued; the extension posts them one by one. 1 has no reply yet and waits.');
        $this->assertSame(['queued', 'queued', 'held'], [$a->fresh()->status, $b->fresh()->status, $c->fresh()->status]);
        $this->actingAs($this->admin())->postJson(route('linkedin-comments.action'), ['action' => 'approve_all', 'ids' => [$a->id]])->assertStatus(422);

        $this->actingAs($this->admin())->postJson(route('linkedin-comments.ai'), ['on' => 0])->assertOk()->assertJsonPath('data.aiAll', false);
        $this->assertFalse($s->fresh()->aiWritesEveryReply());
        (new LinkedinReplyEngine($s->fresh()))->ingest($post, [['commentUrn' => 'urn:li:comment:(urn:li:activity:555,8)', 'authorProfileId' => 'ACoAAAdee0000008', 'authorName' => 'Dee', 'text' => 'Where is this farm?']]);
        $this->assertSame('new', LinkedinComment::where('authorName', 'Dee')->value('status'), 'switched off: only listed');

        $this->actingAs($this->admin())->get(route('linkedin-comments.index'))->assertOk()
            ->assertSee('AI writes a reply for every comment')->assertSee('Approve every reply shown')->assertSee('id="liAiAll"', false);
    }

    public function test_another_admins_comments_are_not_theirs_to_approve(): void
    {
        $this->ai();
        $other = $this->admin('mira@example.test');
        $c = LinkedinComment::create(['usersId' => $this->admin()->id, 'postId' => $this->myPost()->id, 'commentUrn' => 'urn:li:comment:(urn:li:activity:555,5)',
            'authorName' => 'Eve', 'body' => 'Hi', 'status' => 'held', 'replyText' => 'Hello!', 'delete_status' => 'active']);

        $this->actingAs($other)->postJson(route('linkedin-comments.action'), ['action' => 'approve_all', 'ids' => [$c->id]])->assertStatus(422);
        $this->actingAs($other)->postJson(route('linkedin-comments.action'), ['id' => $c->id, 'action' => 'approve', 'replyText' => 'Hi'])->assertStatus(404);
        $this->assertSame('held', $c->fresh()->status);
    }
}
