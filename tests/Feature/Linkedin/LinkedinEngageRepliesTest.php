<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinEngageReply;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinEngageReplies;
use App\Services\Linkedin\LinkedinExtension;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-08: "in the linkedin auto engagement, have a reply if someone replies
 * to your comment and react to that comment as well. of course you need to read
 * the comment as well before replying."
 *
 * Each post the admin commented on (Engage) is looked at again for a week
 * (engage_replies, extension 1.7.0); each reply under the comment is read by
 * the AI, answered in the thread and liked (engage_reply).
 */
class LinkedinEngageRepliesTest extends LinkedinTestCase
{
    protected string $agentVersion = '1.7.0';

    private const POST = 'Our phones ring all day with people asking if we have a table free tonight. We love it, but it is a lot for a small team!';

    private const COMMENT = 'A full house is a great problem to have! An online booking page takes a lot of those calls off the phone.';

    private function setup_(array $over = []): LinkedinSetting
    {
        return $this->settings(array_merge(['outreachEnabled' => false, 'commentsEnabled' => false, 'engageEnabled' => true, 'engageContacts' => false,
            'engageApproval' => 'auto', 'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'agentVersion' => '1.7.0', 'activeFrom' => '06:00', 'activeTo' => '22:00'], $over));
    }

    private function commented(array $over = []): LinkedinEngagement
    {
        return LinkedinEngagement::create(array_merge(['usersId' => $this->admin()->id, 'activityUrn' => 'urn:li:activity:7001',
            'postUrl' => 'https://www.linkedin.com/feed/update/urn:li:activity:7001/', 'postText' => self::POST, 'authorName' => 'Maria Santos',
            'postedAt' => LinkedinSetting::now()->subHours(6), 'status' => 'commented', 'commentText' => self::COMMENT,
            'commentedAt' => LinkedinSetting::now()->subHours(3), 'repliesCheckAt' => LinkedinSetting::now()->subMinute(), 'delete_status' => 'active'], $over));
    }

    /** Written straight to the table: the test's copy of a row goes stale once the extension reports. */
    private function set($row, array $values): void
    {
        $row->newQuery()->whereKey($row->getKey())->update($values);
    }

    private function claude(string ...$texts): void
    {
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
        }
        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    private function item(string $name, string $text, array $over = []): array
    {
        return array_merge(['commentUrn' => null, 'authorProfileId' => 'ACoAA' . substr(md5($name), 0, 12), 'authorPublicId' => null, 'authorName' => $name,
            'authorHeadline' => 'Owner at ' . $name . ' Cafe', 'text' => $text, 'createdAt' => LinkedinSetting::now()->subHour()->getTimestampMs(), 'isMine' => false], $over);
    }

    private function mine(string $text): array
    {
        return $this->item('Rey Admin', $text, ['authorProfileId' => 'ACoAAMeMeMeMeMe1', 'isMine' => true]);
    }

    /** One look at the post, answered with this thread. */
    private function look(array $items, bool $found = true, ?string $commentUrn = 'urn:li:comment:(activity:7001,9001)'): array
    {
        $this->skipPause();
        $res = $this->agent('POST', '/api/linkedin/v1/next')->assertOk();
        $task = $res->json('data.task');
        $this->assertSame('engage_replies', $task['type'] ?? null, $res->getContent());
        $this->report($task['id'], true, $found ? ['found' => true, 'via' => 'api', 'commentUrn' => $commentUrn, 'items' => $items] : ['found' => false, 'via' => 'page']);

        return $task;
    }

    public function test_a_reply_under_my_comment_is_read_answered_by_the_ai_and_liked(): void
    {
        $this->setup_(['engageServices' => 'We build fast websites and online booking for small restaurants.']);
        $e = LinkedinEngagement::create(['usersId' => $this->admin()->id, 'activityUrn' => 'urn:li:activity:7001', 'postText' => self::POST, 'authorName' => 'Maria Santos',
            'postedAt' => LinkedinSetting::now()->subHours(2), 'status' => 'queued', 'commentText' => self::COMMENT, 'delete_status' => 'active']);

        // The comment goes out; the first look for replies is an hour and a half to three later.
        $task = $this->nextTask();
        $this->assertSame('comment_post', $task['type']);
        $this->report($task['id'], true, ['commentUrn' => null, 'liked' => true, 'via' => 'page']);
        $e->refresh();
        $minutes = LinkedinSetting::now()->diffInMinutes($e->repliesCheckAt);
        $this->assertTrue($minutes >= 90 && $minutes <= 180, 'first look in ' . $minutes . ' minutes');
        $this->skipPause();
        $this->assertNotSame('engage_replies', $this->nextTask()['type'] ?? null, 'not yet');

        $this->travel(181)->minutes();
        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('engage_replies', $task['type']);
        $this->assertSame(['urn:li:activity:7001', self::COMMENT, 'Rey Admin', null, 'test-admin'],
            [$task['payload']['activityUrn'], $task['payload']['myText'], $task['payload']['myName'], $task['payload']['myCommentUrn'], $task['payload']['mePublicId']]);

        // Ana asks a question; Ben sends only an emoji.
        $this->report($task['id'], true, ['found' => true, 'via' => 'page', 'commentUrn' => 'urn:li:comment:(activity:7001,9001)', 'items' => [
            $this->item('Ana Cruz', 'Did the booking page really cut the calls? How long did it take to set up?', ['commentUrn' => 'urn:li:comment:(activity:7001,9002)']),
            $this->item('Ben Reyes', "\u{1F44F}\u{1F525}", ['commentUrn' => 'urn:li:comment:(activity:7001,9003)']),
        ]]);
        $e->refresh();
        $this->assertSame('urn:li:comment:(activity:7001,9001)', $e->commentUrn, 'my comment\'s id is kept once seen');
        $this->assertSame([2, 1, 0], [$e->replyCount, $e->repliesChecks, $e->repliesMissed]);
        $next = LinkedinSetting::now()->diffInMinutes($e->repliesCheckAt);
        $this->assertTrue($next >= 180 && $next <= 300, 'on the first day, again in 3-5 hours (' . $next . ')');

        $ana = LinkedinEngageReply::where('authorName', 'Ana Cruz')->first();
        $ben = LinkedinEngageReply::where('authorName', 'Ben Reyes')->first();
        $this->assertSame(['queued', false, null], [$ana->status, $ana->likeOnly, $ana->replyText]);
        $this->assertSame(['queued', true], [$ben->status, $ben->likeOnly]);
        $wait = LinkedinSetting::now()->diffInMinutes($ana->dueAt);
        $this->assertTrue($wait >= 15 && $wait <= 60, 'never answered within seconds (' . $wait . ')');
        $this->assertSame(2, LinkedinActivity::where('type', 'engage_reply_found')->count());

        // The AI reads the reply (with the post and my comment) and answers it; its leading name is taken off.
        $this->claude('Ana, it did! The calls dropped by about half in the first week, and the page took an afternoon to set up.');
        $this->assertSame(1, LinkedinEngageReplies::draftPending());
        $this->assertSame('It did! The calls dropped by about half in the first week, and the page took an afternoon to set up.', $ana->fresh()->replyText);
        Http::assertSent(function (Request $r) {
            $system = (string) $r['system'];
            $user = (string) $r['messages'][0]['content'];

            return str_contains($system, 'Read the reply carefully and answer what it actually says') && str_contains($system, 'answer exactly SKIP')
                && str_contains($system, 'never start with their name') && str_contains($user, self::POST) && str_contains($user, self::COMMENT)
                && str_contains($user, 'The reply to answer now, by Ana Cruz') && str_contains($user, 'How long did it take to set up?')
                && str_contains($user, 'What I do (only if they ask about it)');
        });

        // Not before its time; then both go out: an answer with a like, and a like alone.
        $this->skipPause();
        $this->assertNotSame('engage_reply', $this->nextTask()['type'] ?? null);
        $this->travel(61)->minutes();
        $sent = [];
        for ($i = 0; $i < 2; $i++) {
            $this->skipPause();
            $task = $this->nextTask();
            $this->assertSame('engage_reply', $task['type'] ?? null, 'answer ' . ($i + 1));
            $sent[$task['payload']['replyAuthor']] = $task['payload'];
            $this->report($task['id'], true, ['liked' => true, 'replyUrn' => null, 'via' => 'page']);
        }
        $this->assertSame([$ana->fresh()->replyText, true, 'Did the booking page really cut the calls? How long did it take to set up?', 'urn:li:comment:(activity:7001,9002)', 'urn:li:comment:(activity:7001,9001)'],
            [$sent['Ana Cruz']['text'], $sent['Ana Cruz']['like'], $sent['Ana Cruz']['replyText'], $sent['Ana Cruz']['replyUrn'], $sent['Ana Cruz']['myCommentUrn']]);
        $this->assertSame(['', true], [$sent['Ben Reyes']['text'], $sent['Ben Reyes']['like']]);

        $this->assertSame(['replied', true], [$ana->fresh()->status, $ana->fresh()->liked]);
        $this->assertSame(['replied', 'Liked'], [$ben->fresh()->status, $ben->fresh()->statusNote]);
        $this->assertSame(1, LinkedinActivity::where('type', 'engage_replied')->count(), 'a like alone is not an answer');
        $soon = LinkedinSetting::now()->diffInMinutes($e->fresh()->repliesCheckAt);
        $this->assertTrue($soon >= 120 && $soon <= 240, 'looked at again soon: they may answer back (' . $soon . ')');

        // The list shows them as answered, with a link that opens the reply on LinkedIn.
        $rows = $this->actingAs($this->admin())->getJson(route('linkedin-flows.comments-data', ['tab' => 'replies']))->assertOk()->json('data.replies');
        $this->assertCount(2, $rows);
        $row = collect($rows)->firstWhere('authorName', 'Ana Cruz');
        $this->assertSame('Answered', $row['statusLabel']);
        $this->assertStringContainsString('replyUrn=urn%3Ali%3Acomment%3A%28activity%3A7001%2C9002%29', $row['link']);
        $this->assertStringContainsString('dashCommentUrn=urn%3Ali%3Afsd_comment%3A%289001%2Curn%3Ali%3Aactivity%3A7001%29', $row['link']);
        $this->assertSame('Liked', collect($rows)->firstWhere('authorName', 'Ben Reyes')['statusLabel']);

        // The next look sees the same replies (and my answer under them): nothing new.
        $this->travel(5)->hours();
        $this->look([
            $this->item('Ana Cruz', 'Did the booking page really cut the calls? How long did it take to set up?', ['commentUrn' => 'urn:li:comment:(activity:7001,9002)']),
            $this->item('Ben Reyes', "\u{1F44F}\u{1F525}", ['commentUrn' => 'urn:li:comment:(activity:7001,9003)']),
            $this->mine('It did! The calls dropped by about half in the first week.'),
        ]);
        $this->assertSame(2, LinkedinEngageReply::count());
    }

    public function test_replies_already_answered_too_old_or_my_own_are_never_answered(): void
    {
        $this->setup_();
        $e = $this->commented();
        $this->look([
            $this->item('Ana Cruz', 'Love this! What booking tool do you use?'),
            $this->mine('We use a simple one we built ourselves, happy to show you.'),
            // read from the page: no id, and my own name instead of my id
            $this->item('Rey Admin', 'Thanks everyone!', ['authorProfileId' => null, 'isMine' => false]),
            $this->item('Old Timer', 'Great point.', ['createdAt' => LinkedinSetting::now()->subDays(6)->getTimestampMs()]),
            $this->item('Carla Lim', 'Same here, our phones never stop.'),
        ]);
        $rows = LinkedinEngageReply::orderBy('id')->get()->keyBy('authorName');
        $this->assertSame(['Ana Cruz', 'Old Timer', 'Carla Lim'], $rows->keys()->all(), 'my own words are never kept as a reply');
        $this->assertSame(['replied', 'You answered on LinkedIn'], [$rows['Ana Cruz']->status, $rows['Ana Cruz']->statusNote]);
        // Carla wrote after my last words: hers is still to answer.
        $this->assertSame('queued', $rows['Carla Lim']->status);
        $this->assertSame('skipped', $rows['Old Timer']->status);
        $this->assertStringContainsString('too late', $rows['Old Timer']->statusNote);

        // A reply that was waiting, answered by hand on LinkedIn before ours went out: not sent.
        $f = $this->commented(['activityUrn' => 'urn:li:activity:7002']);
        $this->set($e, ['repliesCheckAt' => null]);
        $this->look([$this->item('Dan Uy', 'How much does it cost?')]);
        $dan = LinkedinEngageReply::where('authorName', 'Dan Uy')->first();
        $this->assertSame('queued', $dan->status);
        $this->set($f, ['repliesCheckAt' => LinkedinSetting::now()->subMinute()]);
        $this->look([$this->item('Dan Uy', 'How much does it cost?'), $this->mine('Sent you a message!')]);
        $this->assertSame(['replied', 'You answered on LinkedIn', null], [$dan->fresh()->status, $dan->fresh()->statusNote, $dan->fresh()->answeredAt]);
    }

    public function test_someone_who_writes_twice_gets_one_answer_and_a_thread_gets_three_at_most(): void
    {
        $this->setup_();
        $e = $this->commented();
        $this->look([$this->item('Ana Cruz', 'Which tool do you use?')]);
        $this->set($e, ['repliesCheckAt' => LinkedinSetting::now()->subMinute()]);
        $this->look([$this->item('Ana Cruz', 'Which tool do you use?'), $this->item('Ana Cruz', 'Also, does it work with Facebook bookings?')]);
        $ana = LinkedinEngageReply::where('authorName', 'Ana Cruz')->orderBy('id')->get();
        $this->assertSame(['skipped', 'queued'], $ana->pluck('status')->all());
        $this->assertSame('They wrote again; their newest reply is answered', $ana[0]->statusNote);

        // The AI sees her first reply too.
        $this->claude('It does, the bookings from Facebook land in the same calendar.');
        LinkedinEngageReplies::draftPending();
        Http::assertSent(fn (Request $r) => str_contains((string) $r['messages'][0]['content'], "The conversation under my comment so far (oldest first):\n- Ana Cruz: Which tool do you use?"));

        // Three answers in this thread already: a fourth person is left for the admin.
        foreach (['Ben', 'Carla'] as $who) {
            LinkedinEngageReply::create(['usersId' => $this->admin()->id, 'engagementId' => $e->id, 'authorName' => $who, 'body' => 'Nice!', 'status' => 'replied',
                'replyText' => 'Thank you!', 'answeredAt' => LinkedinSetting::now(), 'delete_status' => 'active']);
        }
        $this->set($e, ['repliesCheckAt' => LinkedinSetting::now()->subMinute()]);
        $this->look([$this->item('Dan Uy', 'What about walk-ins?')]);
        $dan = LinkedinEngageReply::where('authorName', 'Dan Uy')->first();
        $this->assertSame('skipped', $dan->status);
        $this->assertStringContainsString('already answered 3 times', $dan->statusNote);
    }

    public function test_held_answers_wait_for_approval_and_reply_now_goes_out_at_once(): void
    {
        $this->setup_(['engageApproval' => 'review']);
        $e = $this->commented();
        $this->look([$this->item('Ana Cruz', 'How long did the booking page take to set up?', ['commentUrn' => 'urn:li:comment:(activity:7001,9002)'])]);
        $ana = LinkedinEngageReply::first();
        $this->assertSame('held', $ana->status);

        $this->claude('About an afternoon, most of it choosing the photos.');
        LinkedinEngageReplies::draftPending();
        $this->assertSame(['held', 'About an afternoon, most of it choosing the photos.', 'Written by the AI: check it, then approve'], [$ana->fresh()->status, $ana->fresh()->replyText, $ana->fresh()->statusNote]);
        $data = $this->actingAs($this->admin())->getJson(route('linkedin-flows.comments-data', ['tab' => 'replies']))->assertOk()->json('data');
        $this->assertSame([1, 1], [$data['counts']['replies'], $data['counts']['repliesHeld']]);
        $this->assertSame('About an afternoon, most of it choosing the photos.', $data['replies'][0]['replyText']);
        $this->assertTrue($data['replies'][0]['editable']);

        $action = fn (array $body) => $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-reply-action'), array_merge(['id' => $ana->id], $body));
        $this->travelTo(Carbon::parse('2026-11-25 23:30:00', 'Asia/Manila')); // outside the active hours
        $action(['action' => 'now', 'replyText' => '', 'like' => 1])->assertStatus(422)->assertSee('Write the answer first.');
        $action(['action' => 'now', 'replyText' => 'About an afternoon! Most of it was choosing the photos.', 'like' => 0])->assertOk()->assertSee('extension');
        $task = $this->nextTask();
        $this->assertSame(['engage_reply', 'About an afternoon! Most of it was choosing the photos.', false], [$task['type'], $task['payload']['text'], $task['payload']['like']]);
        $this->report($task['id'], true, ['liked' => false, 'via' => 'page']);
        $this->assertSame('replied', $ana->fresh()->status);
        $action(['action' => 'skip'])->assertStatus(422)->assertSee('already answered');

        // Skip and approve on another.
        $this->set($e, ['repliesCheckAt' => LinkedinSetting::now()->subMinute()]);
        $this->travelTo(Carbon::parse('2026-11-26 10:00:00', 'Asia/Manila'));
        $this->look([$this->item('Ben Reyes', 'Where is your shop?')]);
        $ben = LinkedinEngageReply::where('authorName', 'Ben Reyes')->first();
        $action = fn (array $body) => $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-reply-action'), array_merge(['id' => $ben->id], $body));
        $action(['action' => 'skip'])->assertOk();
        $this->assertSame('skipped', $ben->fresh()->status);
        $action(['action' => 'approve', 'replyText' => 'We are online, anywhere in the Philippines!'])->assertOk()->assertSee('Answer queued.');
        $this->assertSame(['queued', 'Approved by you'], [$ben->fresh()->status, $ben->fresh()->statusNote]);
    }

    public function test_the_ai_leaves_spam_and_hostile_replies_alone(): void
    {
        $this->setup_();
        $this->commented();
        $this->look([$this->item('Spam Bot', 'Earn $5000 a week from home, DM me now!!!')]);
        $this->claude('SKIP');
        $this->assertSame(0, LinkedinEngageReplies::draftPending());
        $row = LinkedinEngageReply::first();
        $this->assertSame('skipped', $row->status);
        $this->assertStringContainsString('not one to answer', $row->statusNote);
    }

    public function test_older_extensions_are_never_asked_and_the_admin_is_told_to_update(): void
    {
        $this->agentVersion = '1.6.2';
        $this->setup_(['agentVersion' => '1.6.2']);
        $e = $this->commented();
        $this->openPlan(0, 0);
        $this->assertNull($this->nextTask(), 'no look for replies with 1.6.2');

        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-check-replies'), ['id' => $e->id])->assertStatus(422)->assertSee('needs version 1.7.0');
        $this->actingAs($this->admin())->get($this->postsFlowUrl())->assertOk()->assertSee('Download version 1.7.0');
        $this->assertTrue(version_compare(LinkedinExtension::version(), LinkedinEngageReplies::VERSION, '>='), 'the extension offered for download reads replies');
    }

    public function test_check_replies_now_and_a_post_where_my_comment_is_not_found_is_let_go(): void
    {
        $this->setup_(['activeFrom' => '12:00', 'activeTo' => '22:00']); // 10 AM now: outside the active hours
        $e = $this->commented(['repliesCheckAt' => LinkedinSetting::now()->addHours(4)]);
        $this->openPlan(0, 0);
        $this->assertNull($this->nextTask());
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-check-replies'), ['id' => $e->id])->assertOk()->assertSee('Looking for replies');
        $this->travel(2)->minutes();
        $task = $this->nextTask();
        $this->assertSame(['engage_replies', $e->id], [$task['type'], $task['payload']['engagementId']]);
        $this->report($task['id'], true, ['found' => false, 'via' => 'page']);
        $this->assertSame(1, $e->fresh()->repliesMissed);
        $this->assertNotNull($e->fresh()->repliesCheckAt);

        // A failed look counts as a miss too; the third in a row lets the post go.
        $this->travelTo(Carbon::parse('2026-11-26 13:00:00', 'Asia/Manila'));
        $this->openPlan(0, 0);
        LinkedinSetting::query()->update(['meSyncedAt' => LinkedinSetting::now()]);
        $this->set($e, ['repliesCheckAt' => LinkedinSetting::now()->subMinute()]);
        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('engage_replies', $task['type'] ?? null);
        $this->report($task['id'], false, [], ['code' => 'replies_unreadable', 'message' => 'The post page did not open.']);
        $this->assertSame(2, $e->fresh()->repliesMissed);
        $this->set($e, ['repliesCheckAt' => LinkedinSetting::now()->subMinute()]);
        $this->look([], false);
        $this->assertSame([3, null], [$e->fresh()->repliesMissed, $e->fresh()->repliesCheckAt]);

        // Ten days after the comment, the post is no longer looked at.
        $f = $this->commented(['activityUrn' => 'urn:li:activity:7003', 'commentedAt' => LinkedinSetting::now()->subDays(9)->subHours(23)]);
        $this->look([]);
        $this->assertNull($f->fresh()->repliesCheckAt);
    }

    /** 2026-12-09: "we want to track those (maybe up to 10 days only)". */
    public function test_a_commented_post_is_watched_for_ten_days_with_one_last_look_near_the_end(): void
    {
        $this->setup_();
        $now = LinkedinSetting::now();

        // Past the first week (the old end): still looked at, every day and a half to two.
        $a = $this->commented(['activityUrn' => 'urn:li:activity:7101', 'commentedAt' => $now->copy()->subDays(7)->subHours(2)]);
        $this->look([$this->item('Ana Cruz', 'Late to this, but how long did the booking page take to set up?', ['createdAt' => $now->copy()->subHours(5)->getTimestampMs()])]);
        $minutes = $now->diffInMinutes($a->fresh()->repliesCheckAt);
        $this->assertTrue($minutes >= 2160 && $minutes <= 2880, 'after a week, again in 36-48 hours (' . $minutes . ')');
        $this->assertSame('queued', LinkedinEngageReply::where('authorName', 'Ana Cruz')->value('status'), 'a reply on day 7 is answered');

        // Day 5: about once a day.
        $b = $this->commented(['activityUrn' => 'urn:li:activity:7102', 'commentedAt' => $now->copy()->subDays(5)]);
        $this->look([]);
        $minutes = $now->diffInMinutes($b->fresh()->repliesCheckAt);
        $this->assertTrue($minutes >= 1200 && $minutes <= 1680, 'on day 5, again in 20-28 hours (' . $minutes . ')');

        // Day 8 and 20 hours: the next look would pass day 10, so the last one comes just before the end.
        $c = $this->commented(['activityUrn' => 'urn:li:activity:7103', 'commentedAt' => $now->copy()->subDays(8)->subHours(20)]);
        $this->look([]);
        $c = $c->fresh();
        $end = $c->commentedAt->copy()->addDays(10);
        $this->assertTrue($c->repliesCheckAt->between($end->copy()->subMinutes(90), $end), 'last look at ' . $c->repliesCheckAt . ', the end is ' . $end);

        // That last look: nothing after it.
        $this->travelTo($c->repliesCheckAt->copy()->addMinute());
        $this->openPlan(0, 0);
        LinkedinSetting::query()->update(['meSyncedAt' => LinkedinSetting::now()]);
        $this->set($a, ['repliesCheckAt' => LinkedinSetting::now()->addDay()]);
        $this->set($b, ['repliesCheckAt' => LinkedinSetting::now()->addDay()]);
        $task = $this->look([]);
        $this->assertSame($c->id, $task['payload']['engagementId']);
        $this->assertNull($c->fresh()->repliesCheckAt);
    }

    public function test_comments_from_the_last_ten_days_are_looked_at_again_after_the_update(): void
    {
        $this->setup_();
        $now = LinkedinSetting::now();
        $weekOld = $this->commented(['activityUrn' => 'urn:li:activity:7201', 'commentedAt' => $now->copy()->subDays(8), 'repliesCheckAt' => null]);
        $notFound = $this->commented(['activityUrn' => 'urn:li:activity:7202', 'commentedAt' => $now->copy()->subDays(3), 'repliesCheckAt' => null, 'repliesMissed' => 3]);
        $tooOld = $this->commented(['activityUrn' => 'urn:li:activity:7203', 'commentedAt' => $now->copy()->subDays(11), 'repliesCheckAt' => null]);

        (require base_path('database/migrations/2026_12_09_200000_linkedin_engage_replies_ten_days.php'))->up();

        $this->assertNotNull($weekOld->fresh()->repliesCheckAt, 'let go when the week was over: looked at again');
        $this->assertNull($notFound->fresh()->repliesCheckAt, 'my comment kept not being found: stays let go');
        $this->assertNull($tooOld->fresh()->repliesCheckAt, 'over 10 days old');
    }

    public function test_an_answer_that_cannot_go_out_is_retried_then_given_back_to_the_admin(): void
    {
        $this->setup_();
        $this->commented();
        $this->look([$this->item('Ana Cruz', 'How long did it take?', ['createdAt' => LinkedinSetting::now()->subHour()->getTimestampMs()])]);
        $ana = LinkedinEngageReply::first();
        $this->set($ana, ['replyText' => 'About an afternoon.', 'dueAt' => LinkedinSetting::now()->subMinute()]);
        for ($i = 1; $i <= 3; $i++) {
            $this->skipPause();
            $task = $this->nextTask();
            $this->assertSame('engage_reply', $task['type'], 'try ' . $i);
            $this->report($task['id'], false, [], ['code' => 'no_reply_box', 'message' => 'LinkedIn\'s reply box did not open under Ana Cruz\'s reply.']);
        }
        $ana->refresh();
        $this->assertSame('failed', $ana->status);
        $this->assertStringContainsString('Could not be answered after 3 tries', $ana->statusNote);

        // Their reply is gone: skipped at once.
        $this->set($ana, ['status' => 'queued', 'attempts' => 0]);
        $this->skipPause();
        $task = $this->nextTask();
        $this->report($task['id'], false, [], ['code' => 'not_found', 'message' => 'The post is gone from LinkedIn.']);
        $this->assertSame('skipped', $ana->fresh()->status);

        // An unclear answer is never sent twice.
        $this->set($ana, ['status' => 'queued', 'attempts' => 0, 'statusNote' => null]);
        $this->skipPause();
        $task = $this->nextTask();
        $this->report($task['id'], false, [], ['code' => 'write_unknown', 'message' => 'Reply was pressed, but it was not clear whether LinkedIn took it.']);
        $this->assertSame('replied', $ana->fresh()->status);
        $this->skipPause();
        $this->assertNotSame('engage_reply', $this->nextTask()['type'] ?? null);
    }

    public function test_the_extension_reads_the_thread_and_answers_in_linkedins_own_reply_box(): void
    {
        $dir = LinkedinExtension::folder();
        $linkedin = file_get_contents($dir . '/linkedin.js');
        $this->assertStringContainsString('engage_replies: engageReplies,', $linkedin);
        $this->assertStringContainsString('engage_reply: engageReply,', $linkedin);
        $this->assertStringContainsString("throw new LiError('api_unreadable'", $linkedin, 'the post page is read when the API cannot be');
        $this->assertStringContainsString("like.getAttribute('aria-pressed') === 'true'", $linkedin, 'a reply already liked is never un-liked');
        $background = file_get_contents($dir . '/background.js');
        $this->assertStringContainsString("first.error.code === 'api_unreadable'", $background);
        $this->assertStringContainsString("postPage(task.payload, task.payload.replyUrn)", $background);
        $observe = file_get_contents($dir . '/observe.js');
        $this->assertStringContainsString('if (/urn:li:(fsd_)?comment:/.test(String(raw || \'\'))) return null;', $observe, 'an answer to a reply is never learned as how comments are sent');
    }
}
