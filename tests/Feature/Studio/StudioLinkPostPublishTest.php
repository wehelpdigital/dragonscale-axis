<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Models\StudioShareSetting;
use App\Services\Studio\Platforms\LinkedinPlatform;
use App\Services\Studio\StudioExtensionPosts;
use App\Services\Studio\StudioLinks;
use App\Services\Studio\StudioPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * 2026-12-18, the user: "have a feature to be able to share a link or a youtube
 * video ... when i just share a link or schedule to post it, it does not auto
 * create the preview of it in the social media." A link post (StudioPost::link,
 * no file) goes out the way each platform draws its preview card: Facebook's
 * feed `link`, LinkedIn's article, a Pinterest pin of the preview picture that
 * opens the link, X's words with the link, and through the Sharer extension
 * (1.9.0) the profile's post box and Reddit's "Link" tab. Instagram, TikTok and
 * YouTube cannot show one and say so before anything is sent.
 */
class StudioLinkPostPublishTest extends StudioTestCase
{
    private const URL = 'https://example.com/stories/rice-prices';

    /** A 1 x 1 PNG: the link's preview picture as its site serves it. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private string $key = '';

    private string $version = StudioExtensionPosts::LINK_AGENT;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Route::has('studio-public-media')) {
            Route::get('/studio-public-media/{id}/{name}', fn () => 'file')->name('studio-public-media');
            Route::getRoutes()->refreshNameLookups();
        }
        StudioSetting::put('links.enabled', '0'); // captions go out as written
        LinkedinPlatform::$resolveHost = fn () => ['93.184.216.34'];
    }

    protected function tearDown(): void
    {
        LinkedinPlatform::$resolveHost = null;
        parent::tearDown();
    }

    private function link(array $over = []): array
    {
        return array_merge([
            'url' => self::URL, 'title' => 'Rice prices fall in Nueva Ecija', 'description' => 'Farmgate prices dropped for the third week.',
            'image' => 'https://cdn.example.com/rice.png', 'site' => 'Example News', 'kind' => 'page',
        ], $over);
    }

    /** A link post due a minute ago (no files), going to each account. */
    private function due(array $accounts, string $caption = 'Worth a read before you sell.', array $link = []): StudioPost
    {
        $first = $accounts[0];
        $post = StudioPost::create([
            'usersId' => $this->admin()->id, 'brandId' => $first->brandId,
            'mediaId' => null, 'mediaIds' => null, 'link' => $link ?: $this->link(),
            'caption' => $caption, 'scheduledAt' => now('Asia/Manila')->subMinute(), 'status' => 'scheduled', 'delete_status' => 'active',
        ]);
        foreach ($accounts as $a) {
            StudioPostTarget::create(['postId' => $post->id, 'accountId' => $a->id, 'platform' => $a->platform, 'status' => 'scheduled',
                'options' => [], 'scheduledAt' => now('Asia/Manila')->subMinute(), 'delete_status' => 'active']);
        }

        return $post;
    }

    private function target(StudioPost $post, string $platform): StudioPostTarget
    {
        return StudioPostTarget::where('postId', $post->id)->where('platform', $platform)->firstOrFail();
    }

    private function facebook(): StudioAccount
    {
        return $this->account('facebook', ['externalId' => '111', 'accessToken' => 'page-token', 'meta' => ['pageId' => '111']]);
    }

    private function linkedin(): StudioAccount
    {
        return $this->account('linkedin', ['externalId' => 'abc123', 'accessToken' => 'li-token']);
    }

    private function pinterest(): StudioAccount
    {
        return $this->account('pinterest', ['externalId' => '5551', 'accessToken' => 'pina-token', 'tokenExpiresAt' => now('Asia/Manila')->addDays(20),
            'meta' => ['boardName' => 'Farm tips', 'privacy' => 'PUBLIC', 'public' => true, 'userId' => '99', 'sandbox' => false]]);
    }

    private function linkedinFakes(array $more = []): void
    {
        Http::fake($more + [
            'api.linkedin.com/rest/images?action=initializeUpload' => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/thumb', 'image' => 'urn:li:image:T1']]),
            'www.linkedin.com/dms-uploads/*' => Http::response('', 201),
            'api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:71']),
        ]);
    }

    // ------------------------------------------------------------------
    // Facebook Page

    public function test_a_facebook_page_link_post_sends_the_link_for_its_card(): void
    {
        $post = $this->due([$this->facebook()]);
        Http::fake(['graph.facebook.com/v27.0/111/feed' => Http::response(['id' => '111_401'])]);

        StudioPublisher::publishDue();

        $t = $this->target($post, 'facebook');
        $this->assertSame(['published', '111_401'], [$t->status, $t->externalId], (string) $t->lastError);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/111/feed') && $r['link'] === self::URL
            && $r['message'] === 'Worth a read before you sell.' && ! isset($r['attached_media']));
    }

    public function test_a_link_post_with_no_words_sends_the_link_alone(): void
    {
        $post = $this->due([$this->facebook()], '');
        Http::fake(['graph.facebook.com/v27.0/111/feed' => Http::response(['id' => '111_402'])]);

        StudioPublisher::publishDue();

        $this->assertSame('published', $this->target($post, 'facebook')->status, (string) $this->target($post, 'facebook')->lastError);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/111/feed') && $r['link'] === self::URL && ! isset($r['message']));
    }

    public function test_platforms_that_draw_no_link_card_refuse_it_before_anything_is_sent(): void
    {
        $instagram = $this->account('instagram', ['externalId' => '1789', 'accessToken' => 'page-token', 'meta' => ['pageId' => '111']]);
        $post = $this->due([$instagram, $this->account('tiktok'), $this->account('youtube')]);
        Http::fake();

        StudioPublisher::publishDue();

        $this->assertSame('Instagram does not show link previews: links in its captions do not open. Take Instagram off this post, or post a photo.',
            $this->target($post, 'instagram')->lastError);
        $this->assertSame('TikTok needs a video: it does not take a link post. Add a video, or take TikTok off this post.', $this->target($post, 'tiktok')->lastError);
        $this->assertStringStartsWith('YouTube needs a video: it does not take a link post.', $this->target($post, 'youtube')->lastError);
        $this->assertSame('failed', $post->fresh()->status);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // LinkedIn

    public function test_a_linkedin_link_post_is_an_article_with_the_preview_picture(): void
    {
        $post = $this->due([$this->linkedin()]);
        $this->linkedinFakes(['cdn.example.com/rice.png' => Http::response(base64_decode(self::PNG), 200, ['Content-Type' => 'image/png'])]);

        StudioPublisher::publishDue();

        $t = $this->target($post, 'linkedin');
        $this->assertSame(['published', 'urn:li:share:71'], [$t->status, $t->externalId], (string) $t->lastError);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/posts') && $r['commentary'] === 'Worth a read before you sell.'
            && $r['content'] === ['article' => ['source' => self::URL, 'title' => 'Rice prices fall in Nueva Ecija',
                'description' => 'Farmgate prices dropped for the third week.', 'thumbnail' => 'urn:li:image:T1']]);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), 'dms-uploads') && $r->body() === base64_decode(self::PNG));
    }

    public function test_a_linkedin_link_post_goes_out_without_a_picture_that_cannot_be_fetched(): void
    {
        $post = $this->due([$this->linkedin()], 'Read this', $this->link(['title' => null, 'description' => null]));
        $this->linkedinFakes(['cdn.example.com/*' => Http::response('gone', 404)]);

        StudioPublisher::publishDue();

        $this->assertSame('published', $this->target($post, 'linkedin')->status, (string) $this->target($post, 'linkedin')->lastError);
        // no title in the preview: the site's name
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/posts') && $r['content'] === ['article' => ['source' => self::URL, 'title' => 'Example News']]);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'initializeUpload'));
    }

    public function test_a_link_picture_on_a_private_address_is_never_fetched(): void
    {
        $post = $this->due([$this->linkedin()], 'Read this', $this->link(['image' => 'http://169.254.169.254/latest/meta-data/']));
        $this->linkedinFakes();

        StudioPublisher::publishDue();

        $this->assertSame('published', $this->target($post, 'linkedin')->status);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '169.254'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/posts') && ! isset($r['content']['article']['thumbnail']));

        // a public name that resolves to this server's own network: refused the same way
        LinkedinPlatform::$resolveHost = fn () => ['10.0.0.5'];
        $this->expectException(\RuntimeException::class);
        LinkedinPlatform::publicAddress('https://pictures.example.com/a.png');
    }

    // ------------------------------------------------------------------
    // Pinterest

    public function test_a_pinterest_link_post_pins_the_preview_picture_and_links_to_the_page(): void
    {
        $post = $this->due([$this->pinterest()], '');
        Http::fake(['api.pinterest.com/v5/pins' => Http::response(['id' => '9200', 'board_id' => '5551'], 201)]);

        StudioPublisher::publishDue();

        $this->assertSame(['published', '9200'], [$this->target($post, 'pinterest')->status, $this->target($post, 'pinterest')->externalId], (string) $this->target($post, 'pinterest')->lastError);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v5/pins') && $r['board_id'] === '5551'
            && $r['media_source'] === ['source_type' => 'image_url', 'url' => 'https://cdn.example.com/rice.png']
            && $r['link'] === self::URL && $r['title'] === 'Rice prices fall in Nueva Ecija');
    }

    public function test_a_pinterest_link_post_without_a_preview_picture_is_refused(): void
    {
        $post = $this->due([$this->pinterest()], 'Read this', $this->link(['image' => null]));
        Http::fake();

        StudioPublisher::publishDue();

        $this->assertStringStartsWith('This link has no preview picture, and a Pinterest pin needs one.', (string) $this->target($post, 'pinterest')->lastError);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // X (turned off in Studio; its driver still knows link posts)

    public function test_x_adds_the_link_to_the_words_once(): void
    {
        $this->xOn();
        $x = $this->account('x', ['accessToken' => 'x-token', 'tokenExpiresAt' => now('Asia/Manila')->addDay()]);
        $plain = $this->due([$x], 'Worth a read');
        $has = $this->due([$x], 'Worth a read: https://example.com/stories/rice-prices/');
        Http::fake(['api.x.com/2/tweets' => Http::sequence()->push(['data' => ['id' => '2001']], 201)->push(['data' => ['id' => '2002']], 201)]);

        StudioPublisher::publishDue();

        $this->assertSame('published', $this->target($plain, 'x')->status, (string) $this->target($plain, 'x')->lastError);
        $this->assertSame('published', $this->target($has, 'x')->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/2/tweets') && $r['text'] === "Worth a read\n\n" . self::URL);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/2/tweets') && $r['text'] === 'Worth a read: https://example.com/stories/rice-prices/');
    }

    // ------------------------------------------------------------------
    // tracked links

    public function test_the_link_posts_own_address_stays_real_while_other_links_are_shortened(): void
    {
        StudioSetting::put('links.enabled', '1');
        $own = 'https://anee.io/blog/soil-test';
        $post = $this->due([$this->facebook()], "Soil tips: {$own}\nMore: https://example.org/more", $this->link(['url' => $own]));
        Http::fake(['graph.facebook.com/v27.0/111/feed' => Http::response(['id' => '111_403'])]);

        StudioPublisher::publishDue();

        $t = $this->target($post, 'facebook');
        $this->assertSame('published', $t->status, (string) $t->lastError);
        $real = $own . '?utm_source=facebook&utm_medium=social&utm_campaign=studio-' . $post->id . '&utm_content=aneeio';
        $this->assertSame($real, StudioLinks::linkFor($t));
        $sent = (string) $t->publishedCaption;
        $this->assertStringContainsString('Soil tips: ' . $real . "\n", $sent, 'the card and the words name the same page');
        $this->assertStringNotContainsString('example.org/more', $sent, 'other links are still shortened');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/111/feed') && $r['link'] === $real && $r['message'] === $sent);
    }

    // ------------------------------------------------------------------
    // the Sharer extension (1.9.0): the Facebook profile and Reddit

    private function paired(string $version = StudioExtensionPosts::LINK_AGENT): void
    {
        $s = StudioShareSetting::for($this->admin()->id);
        $s->update(['enabled' => false, 'dayStart' => '08:00', 'dayEnd' => '21:00']);
        $this->key = $s->issueAgentToken();
        $this->version = $version;
    }

    private function api(string $method, string $path, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => $this->version])->json($method, '/api/studio-share/v1' . $path, $body);
    }

    public function test_a_profile_link_post_carries_the_link_and_waits_for_1_9_0(): void
    {
        $profile = StudioExtensionPosts::addAccount($this->brand('johntugare'), 'fbprofile', [], $this->admin()->id);
        $this->paired('1.8.0');
        $post = $this->due([$profile], '');
        $t = $this->target($post, 'fbprofile');

        StudioPublisher::publishDue();
        $this->assertSame('processing', $t->fresh()->status, (string) $t->fresh()->lastError);

        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);
        $this->assertStringContainsString('version 1.9.0 is needed to post a link post on your Facebook profile', (string) ((array) $t->fresh()->processing)['note']);

        $this->version = StudioExtensionPosts::LINK_AGENT;
        $task = $this->api('POST', '/next')->assertOk()->json('data.task');
        $this->assertSame(['pp-' . $t->id, 'profile_post', true, self::URL, '', []],
            [$task['id'], $task['type'], $task['textOnly'], $task['link'], $task['caption'], $task['media']]);
    }

    public function test_a_reddit_link_post_opens_the_link_tab(): void
    {
        $sub = StudioExtensionPosts::addAccount($this->brand(), 'reddit', ['subreddit' => 'r/PHFarming', 'username' => 'u/anee_io', 'postAs' => 'image'], $this->admin()->id);
        $this->paired();
        $post = $this->due([$sub], '');
        $t = $this->target($post, 'reddit');

        StudioPublisher::publishDue();
        $task = $this->api('POST', '/next')->assertOk()->json('data.task');

        $this->assertSame(['rp-' . $t->id, 'link', 'https://www.reddit.com/r/PHFarming/submit/?type=LINK', 'https://old.reddit.com/r/PHFarming/submit', self::URL, []],
            [$task['id'], $task['kind'], $task['url'], $task['fallbackUrl'], $task['link'], $task['media']]);
        // no words of its own: the link's title is the post's title
        $this->assertSame('Rice prices fall in Nueva Ecija', $task['title']);
        $this->assertFalse($task['bodyAsComment']);
    }
}
