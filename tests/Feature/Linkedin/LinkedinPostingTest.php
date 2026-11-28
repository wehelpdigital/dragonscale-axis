<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinPost;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinOfficialApi;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class LinkedinPostingTest extends LinkedinTestCase
{
    private function connected(): LinkedinSetting
    {
        $s = $this->settings(['liClientId' => '86abc', 'liMemberId' => 'abc123', 'liMemberName' => 'Rey Admin', 'liTokenExpiresAt' => LinkedinSetting::now()->addDays(50)]);
        $s->liClientSecret = 'secret';
        $s->liAccessToken = 'token-xyz';
        $s->save();

        return $s;
    }

    private function scheduled(array $over = []): LinkedinPost
    {
        return LinkedinPost::create(array_merge(['usersId' => $this->admin()->id, 'source' => 'axis', 'body' => 'Hello (world) #Farming',
            'status' => 'scheduled', 'scheduledAt' => LinkedinSetting::now()->subMinute(), 'autoReply' => true, 'delete_status' => 'active'], $over));
    }

    public function test_connecting_with_linkedin_stores_the_token_and_member(): void
    {
        $s = $this->settings(['liClientId' => '86abc']);
        $s->liClientSecret = 'secret';
        $s->save();

        $start = $this->actingAs($this->admin())->get(route('linkedin-oauth.start'));
        $start->assertRedirect();
        $this->assertStringStartsWith(LinkedinOfficialApi::AUTHORIZE_URL, $start->headers->get('Location'));
        $state = session('linkedin_oauth_state');
        $this->assertNotEmpty($state);

        Http::fake([
            'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'token-xyz', 'expires_in' => 5184000]),
            'api.linkedin.com/v2/userinfo' => Http::response(['sub' => 'abc123', 'name' => 'Rey Admin']),
        ]);
        $this->get(route('linkedin-oauth.callback', ['code' => 'the-code', 'state' => $state]))->assertRedirect(route('linkedin-settings.index'))->assertSessionHas('success');

        $s = LinkedinSetting::first();
        $this->assertTrue($s->officialConnected());
        $this->assertSame('token-xyz', $s->liAccessToken);
        $this->assertNotSame('token-xyz', \DB::table('linkedin_settings')->value('liAccessToken'), 'the token is encrypted at rest');
        $this->assertSame(60, $s->tokenDaysLeft());
    }

    public function test_a_wrong_state_is_refused(): void
    {
        $this->settings(['liClientId' => '86abc']);
        $this->actingAs($this->admin())->withSession(['linkedin_oauth_state' => 'expected'])
            ->get(route('linkedin-oauth.callback', ['code' => 'x', 'state' => 'forged']))->assertSessionHas('error');
        Http::assertNothingSent();
    }

    public function test_due_posts_are_published_once(): void
    {
        $this->connected();
        $post = $this->scheduled();
        $later = $this->scheduled(['scheduledAt' => LinkedinSetting::now()->addHour()]);
        Http::fake(['api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:7001'])]);

        $this->artisan('linkedin:run')->assertSuccessful();
        $this->artisan('linkedin:run')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('LinkedIn-Version', '202608') && $request['author'] === 'urn:li:person:abc123'
            && $request['commentary'] === 'Hello \(world\) {hashtag|\#|Farming}' && $request['lifecycleState'] === 'PUBLISHED');
        $this->assertSame('published', $post->fresh()->status);
        $this->assertSame('urn:li:share:7001', $post->fresh()->postUrn);
        $this->assertSame('scheduled', $later->fresh()->status);
        $this->assertSame(1, LinkedinActivity::where('type', 'post_published')->count());
    }

    public function test_linkedin_being_down_is_retried_but_a_refusal_is_not(): void
    {
        $this->connected();
        $down = $this->scheduled();
        Http::fake(['api.linkedin.com/rest/posts' => Http::sequence()->push(['message' => 'oops'], 503)->push(['message' => 'Invalid commentary'], 422)]);

        $this->artisan('linkedin:run');
        $this->assertSame('scheduled', $down->fresh()->status);
        $this->assertSame(1, $down->fresh()->attempts);

        $this->travel(6)->minutes();
        $this->artisan('linkedin:run');
        $this->assertSame('failed', $down->fresh()->status);
        $this->assertStringContainsString('Invalid commentary', $down->fresh()->lastError);
    }

    public function test_a_post_with_a_picture_uploads_it_first(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('linkedin/posts/1/pic.jpg', 'jpeg-bytes');
        $this->connected();
        $post = $this->scheduled(['media' => [['path' => 'linkedin/posts/1/pic.jpg', 'name' => 'pic.jpg', 'mime' => 'image/jpeg']]]);
        Http::fake([
            'api.linkedin.com/rest/images*' => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/abc', 'image' => 'urn:li:image:C4E']]),
            'www.linkedin.com/dms-uploads/*' => Http::response('', 201),
            'api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:ugcPost:9']),
        ]);

        $this->artisan('linkedin:run');

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request->body() === 'jpeg-bytes');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/rest/posts') && data_get($request->data(), 'content.media.id') === 'urn:li:image:C4E');
        $this->assertSame('published', $post->fresh()->status);
    }

    public function test_publishing_needs_a_connection(): void
    {
        $this->settings();
        $this->actingAs($this->admin())->postJson(route('linkedin-posts.save'), ['body' => 'Hi', 'action' => 'now'])
            ->assertStatus(422)->assertJsonPath('success', false);
        $this->actingAs($this->admin())->postJson(route('linkedin-posts.save'), ['body' => 'Hi', 'action' => 'draft'])
            ->assertOk()->assertJsonPath('data.status', 'draft');
        $this->actingAs($this->admin())->postJson(route('linkedin-posts.save'), ['body' => 'Hi', 'action' => 'schedule', 'scheduledAt' => '2026-11-25T09:00'])
            ->assertStatus(422);
    }
}
