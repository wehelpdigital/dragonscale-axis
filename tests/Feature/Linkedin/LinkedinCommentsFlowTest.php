<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinComment;
use App\Models\LinkedinPost;
use App\Models\LinkedinReplyRule;
use App\Models\LinkedinSetting;
use Illuminate\Support\Facades\Http;

class LinkedinCommentsFlowTest extends LinkedinTestCase
{
    private function rules(): void
    {
        LinkedinReplyRule::create(['usersId' => $this->admin()->id, 'name' => 'Guide requests', 'isActive' => true, 'priority' => 1,
            'matchType' => 'keywords', 'keywords' => 'guide, ebook', 'replyMode' => 'template', 'replyBody' => 'Thanks {first_name}! Sending it over now.',
            'approval' => 'auto', 'likeComment' => true, 'dmBody' => 'Here is the guide, {first_name}: https://example.com/guide', 'delete_status' => 'active']);
        LinkedinReplyRule::create(['usersId' => $this->admin()->id, 'name' => 'Everything else', 'isActive' => true, 'priority' => 5,
            'matchType' => 'any', 'replyMode' => 'ai', 'aiInstructions' => 'Thank them warmly.', 'approval' => 'review', 'likeComment' => false, 'delete_status' => 'active']);
    }

    private function comments(): array
    {
        $now = LinkedinSetting::now();

        return [
            ['commentUrn' => 'urn:li:comment:(urn:li:activity:111,1)', 'authorProfileId' => 'ACoAAAana0000001', 'authorName' => 'Ana Lim', 'authorHeadline' => 'Farm owner',
                'authorDistance' => 'DISTANCE_1', 'text' => 'Guide please!', 'createdAt' => $now->copy()->subHour()->toIso8601String()],
            ['commentUrn' => 'urn:li:comment:(urn:li:activity:111,2)', 'authorProfileId' => 'ACoAAAben0000002', 'authorName' => 'Ben Tan', 'authorDistance' => 'DISTANCE_2',
                'text' => 'Great post, very helpful.', 'createdAt' => $now->copy()->subMinutes(30)->toIso8601String()],
            ['commentUrn' => 'urn:li:comment:(urn:li:activity:111,3)', 'authorProfileId' => 'ACoAAMeMeMeMeMe1', 'authorName' => 'Rey Admin', 'text' => 'Thank you all!', 'isMine' => true],
            ['commentUrn' => 'urn:li:comment:(urn:li:activity:111,4)', 'authorProfileId' => 'ACoAAAold0000004', 'authorName' => 'Old Timer', 'text' => 'guide?',
                'createdAt' => '2026-10-20T09:00:00+08:00'],
        ];
    }

    public function test_comments_are_found_answered_and_followed_by_a_message(): void
    {
        $this->settings(['outreachEnabled' => false]);
        $this->rules();

        $task = $this->nextTask();
        $this->assertSame('sync_posts', $task['type']);
        $this->report($task['id'], true, ['items' => [[
            'activityUrn' => 'urn:li:activity:111', 'text' => 'How we doubled our rice yield', 'postedAt' => LinkedinSetting::now()->subDay()->toIso8601String(),
            'reactions' => 42, 'comments' => 4, 'reposts' => 2,
        ]]]);
        $post = LinkedinPost::first();
        $this->assertSame('linkedin', $post->source);
        $this->assertTrue($post->commentsDirty);
        $this->assertSame(42, $post->reactionsCount);

        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('fetch_comments', $task['type']);
        $this->assertSame('urn:li:activity:111', $task['payload']['activityUrn']);
        $this->report($task['id'], true, ['items' => $this->comments()]);

        $this->assertSame(3, LinkedinComment::count(), 'my own comment is not kept');
        $ana = LinkedinComment::where('authorName', 'Ana Lim')->first();
        $this->assertSame('queued', $ana->status);
        $this->assertSame('Thanks Ana! Sending it over now.', $ana->replyText);
        $this->assertSame('Here is the guide, Ana: https://example.com/guide', $ana->dmText);
        $ben = LinkedinComment::where('authorName', 'Ben Tan')->first();
        $this->assertSame('held', $ben->status);
        $this->assertNull($ben->replyText, 'AI replies are written by linkedin:run');
        $old = LinkedinComment::where('authorName', 'Old Timer')->first();
        $this->assertSame('new', $old->status);
        $this->assertSame('Written before auto-reply was switched on', $old->statusNote);
        $this->assertFalse($post->fresh()->commentsDirty);

        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('reply_comment', $task['type']);
        $this->assertSame('urn:li:comment:(urn:li:activity:111,1)', $task['payload']['commentUrn']);
        $this->assertTrue($task['payload']['like']);
        $this->report($task['id'], true, ['replyUrn' => 'urn:li:comment:(urn:li:activity:111,9)']);
        $this->assertSame('replied', $ana->fresh()->status);
        $this->assertSame('queued', $ana->fresh()->dmStatus);

        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('message', $task['type']);
        $this->assertSame('comment', $task['payload']['kind']);
        $this->assertSame('ACoAAAana0000001', $task['payload']['profileId']);
        $this->report($task['id'], true, ['conversationUrn' => 'urn:li:msg_conversation:x']);
        $this->assertSame('sent', $ana->fresh()->dmStatus);
        $this->assertSame(1, LinkedinActivity::where('type', 'comment_replied')->count());
        $this->assertSame(1, LinkedinActivity::where('type', 'comment_dm_sent')->count());
    }

    public function test_ai_replies_are_drafted_then_approved_by_the_admin(): void
    {
        $this->settings(['outreachEnabled' => false, 'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'aiVoice' => 'Rice farmer and agri-tech founder.']);
        $this->rules();
        $post = LinkedinPost::create(['usersId' => $this->admin()->id, 'source' => 'linkedin', 'body' => 'Rice yields', 'status' => 'published',
            'publishedAt' => LinkedinSetting::now()->subDay(), 'activityUrn' => 'urn:li:activity:111', 'autoReply' => true, 'delete_status' => 'active']);
        $comment = LinkedinComment::create(['usersId' => $this->admin()->id, 'postId' => $post->id, 'commentUrn' => 'urn:li:comment:(urn:li:activity:111,2)',
            'authorName' => 'Ben Tan', 'body' => 'Great post', 'status' => 'held', 'ruleId' => LinkedinReplyRule::where('replyMode', 'ai')->value('id'), 'delete_status' => 'active']);

        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => '"Thank you, Ben! Glad it helped."']]])]);
        $this->artisan('linkedin:run')->assertSuccessful();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.anthropic.com') && $request['model'] === 'claude-sonnet-5-5'
            && str_contains($request['system'], 'Rice farmer'));
        $this->assertSame('Thank you, Ben! Glad it helped.', $comment->fresh()->replyText);
        $this->assertSame('held', $comment->fresh()->status, 'a review rule still waits for the admin');

        $this->actingAs($this->admin())->postJson(route('linkedin-comments.action'), ['id' => $comment->id, 'action' => 'approve', 'replyText' => 'Thank you, Ben!'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertSame('queued', $comment->fresh()->status);
        $this->assertSame('Thank you, Ben!', $comment->fresh()->replyText);
    }

    public function test_a_second_comment_by_the_same_person_is_not_answered_twice(): void
    {
        $s = $this->settings(['outreachEnabled' => false]);
        $this->rules();
        $post = LinkedinPost::create(['usersId' => $this->admin()->id, 'source' => 'linkedin', 'body' => 'x', 'status' => 'published',
            'publishedAt' => LinkedinSetting::now(), 'activityUrn' => 'urn:li:activity:222', 'autoReply' => true, 'delete_status' => 'active']);
        (new \App\Services\Linkedin\LinkedinReplyEngine($s))->ingest($post, [
            ['commentUrn' => 'urn:li:comment:(urn:li:activity:222,1)', 'authorProfileId' => 'ACoAAAana0000001', 'authorName' => 'Ana Lim', 'text' => 'guide please'],
            ['commentUrn' => 'urn:li:comment:(urn:li:activity:222,2)', 'authorProfileId' => 'ACoAAAana0000001', 'authorName' => 'Ana Lim', 'text' => 'the ebook too'],
            ['commentUrn' => 'urn:li:comment:(urn:li:activity:222,3)', 'authorProfileId' => 'ACoAAAzed0000003', 'authorName' => 'Zed', 'text' => 'guide', 'repliedByMe' => true],
        ]);
        $statuses = LinkedinComment::orderBy('id')->pluck('status')->all();
        $this->assertSame(['queued', 'new', 'replied'], $statuses);
    }
}
