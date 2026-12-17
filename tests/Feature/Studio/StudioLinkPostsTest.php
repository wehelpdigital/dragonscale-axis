<?php

namespace Tests\Feature\Studio;

use App\Models\StudioPost;
use App\Models\StudioSetting;
use App\Services\Studio\StudioLinkPreview;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-18, the user: "have a feature to be able to share a link or a youtube video. why?
 * because when i just share a link or schedule to post it, it does not auto create the
 * preview of it in the social media." The composer's side: the link's preview read here
 * (StudioLinkPreview: a page's og / twitter tags, a YouTube video's oEmbed), never from a
 * private address, and a link post saved with no files, only to the platforms that show a
 * link's card. (Publishing one: StudioLinkPostPublishTest.)
 */
class StudioLinkPostsTest extends StudioTestCase
{
    private const PAGE = 'https://example.com/stories/rice-prices';

    protected function setUp(): void
    {
        parent::setUp();
        StudioLinkPreview::$checkDns = false;
    }

    protected function tearDown(): void
    {
        StudioLinkPreview::$checkDns = true;
        parent::tearDown();
    }

    private function html(string $head): string
    {
        return '<!doctype html><html><head><meta charset="utf-8">' . $head . '</head><body><p>Hello</p></body></html>';
    }

    private function pageWithTags(): void
    {
        Http::fake([
            'example.com/*' => Http::response($this->html(
                '<title>Rice prices | Example</title>'
                . '<meta property="og:title" content="Rice prices fall in Nueva Ecija &amp; Tarlac">'
                . '<meta name="description" content="Farmgate prices dropped for the third week.">'
                . '<meta property="og:image" content="/img/rice.jpg">'
                . '<meta property="og:site_name" content="Example News">'
            ), 200, ['Content-Type' => 'text/html; charset=utf-8']),
        ]);
    }

    private function save(array $body)
    {
        return $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), array_merge([
            'group' => true, 'caption' => 'Worth a read before you sell your palay.', 'when' => 'later', 'scheduledAt' => '2026-11-26 19:00', 'mediaIds' => [],
        ], $body));
    }

    public function test_a_youtube_video_is_known_by_every_kind_of_address(): void
    {
        foreach ([
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=42s',
            'https://youtu.be/dQw4w9WgXcQ?si=abc',
            'https://m.youtube.com/watch?v=dQw4w9WgXcQ',
            'https://www.youtube.com/shorts/dQw4w9WgXcQ',
            'https://youtube.com/live/dQw4w9WgXcQ?feature=share',
            'https://www.youtube.com/embed/dQw4w9WgXcQ',
        ] as $url) {
            $this->assertSame('dQw4w9WgXcQ', StudioLinkPreview::youtubeId($url), $url);
        }
        foreach (['https://www.youtube.com/watch?v=short', 'https://www.youtube.com/@channel', 'https://notyoutube.com/watch?v=dQw4w9WgXcQ', 'https://example.com/'] as $url) {
            $this->assertNull(StudioLinkPreview::youtubeId($url), $url);
        }
        $this->assertSame('https://anee.io/blog', StudioLinkPreview::clean('  anee.io/blog '));
        $this->assertNull(StudioLinkPreview::clean('not a link'));
        $this->assertNull(StudioLinkPreview::clean('ftp://example.com/file'));
    }

    public function test_a_pages_preview_comes_from_its_tags(): void
    {
        $this->pageWithTags();

        $link = $this->actingAs($this->admin())->postJson(route('studio-scheduler.link'), ['url' => self::PAGE])->assertOk()->json('data.link');

        $this->assertSame(self::PAGE, $link['url']);
        $this->assertSame('Rice prices fall in Nueva Ecija & Tarlac', $link['title']);
        $this->assertSame('Farmgate prices dropped for the third week.', $link['description']);
        $this->assertSame('https://example.com/img/rice.jpg', $link['image'], 'a picture given from the site\'s root becomes a whole address');
        $this->assertSame('Example News', $link['site']);
        $this->assertSame('page', $link['kind']);
        $this->assertTrue($link['found']);
        $this->assertNull($link['note']);
        Http::assertSent(fn (Request $r) => str_contains($r->header('User-Agent')[0] ?? '', 'facebookexternalhit'));
    }

    public function test_a_page_with_no_tags_still_gives_a_card_and_says_why_it_is_bare(): void
    {
        Http::fake(['example.com/*' => Http::response($this->html('<title>Plain page</title>'), 200, ['Content-Type' => 'text/html'])]);

        $link = StudioLinkPreview::get(self::PAGE);

        $this->assertSame('Plain page', $link['title']);
        $this->assertNull($link['image']);
        $this->assertStringContainsString('no preview picture', (string) $link['note']);
    }

    public function test_a_youtube_videos_preview_comes_from_youtube(): void
    {
        Http::fake(['www.youtube.com/oembed*' => Http::response(['title' => 'How to test your soil', 'author_name' => 'anee.io', 'thumbnail_url' => 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg'])]);

        $link = $this->actingAs($this->admin())->postJson(route('studio-scheduler.link'), ['url' => 'https://youtu.be/dQw4w9WgXcQ'])->assertOk()->json('data.link');

        $this->assertSame('youtube', $link['kind']);
        $this->assertSame('dQw4w9WgXcQ', $link['videoId']);
        $this->assertSame('How to test your soil', $link['title']);
        $this->assertSame('Video by anee.io on YouTube', $link['description']);
        $this->assertSame('https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg', $link['image']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oembed') && str_contains(urldecode($r->url()), 'watch?v=dQw4w9WgXcQ'));
    }

    public function test_no_preview_is_read_from_a_private_address(): void
    {
        Http::fake();
        foreach (['http://127.0.0.1/admin', 'http://10.0.0.5/', 'https://192.168.1.1/login', 'http://169.254.169.254/latest/meta-data/', 'http://printer.local/'] as $url) {
            $this->actingAs($this->admin())->postJson(route('studio-scheduler.link'), ['url' => $url])->assertStatus(422)
                ->assertJsonPath('message', 'That address is on a private network, so it has no preview anyone else could see. Use a public web address.');
        }
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.link'), ['url' => 'http://localhost/'])->assertStatus(422);
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.link'), ['url' => ''])->assertStatus(422)->assertJsonPath('message', 'Paste the link first.');
        Http::assertNothingSent();
    }

    public function test_a_link_post_is_saved_with_its_card_and_no_files(): void
    {
        $this->pageWithTags();
        $fb = $this->account('facebook');
        $li = $this->account('linkedin');

        $res = $this->save(['link' => ['url' => self::PAGE, 'title' => 'Typed by someone else', 'image' => 'https://evil.example/x.jpg'], 'targets' => [['accountId' => $fb->id], ['accountId' => $li->id]]])->assertOk();

        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame(self::PAGE, $post->link['url']);
        $this->assertSame('Rice prices fall in Nueva Ecija & Tarlac', $post->link['title'], 'the card is read again here, never taken from the page');
        $this->assertSame('https://example.com/img/rice.jpg', $post->link['image']);
        $this->assertSame([], $post->mediaIdList());
        $this->assertSame([[], []], $post->targets->map(fn ($t) => $t->mediaIdList())->all());
        $this->assertFalse($post->custom);
        $this->assertSame('page', $post->linkData()['kind']);
        $this->assertSame('Worth a read before you sell your palay.', $post->excerpt(80));

        $detail = $this->actingAs($this->admin())->getJson(route('studio-scheduler.show', ['id' => $post->id, 'group' => 1]))->assertOk()->json('data.posts.0');
        $this->assertSame(self::PAGE, $detail['link']['url']);
        $this->assertSame('Example News', $detail['link']['site']);
    }

    public function test_a_link_post_needs_no_words(): void
    {
        $this->pageWithTags();
        $fb = $this->account('facebook');

        $res = $this->save(['caption' => '', 'link' => ['url' => self::PAGE], 'targets' => [['accountId' => $fb->id]]])->assertOk();

        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame('Rice prices fall in Nueva Ecija & Tarlac', $post->excerpt(80), 'a link post with no words is named by its link');
    }

    public function test_a_link_post_goes_only_where_a_links_card_shows(): void
    {
        $this->pageWithTags();
        $ig = $this->account('instagram');
        $yt = $this->account('youtube');
        $pin = $this->account('pinterest', ['meta' => ['boardId' => 'b1']]);

        $this->save(['link' => ['url' => self::PAGE], 'targets' => [['accountId' => $ig->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'Instagram (anee.io: Instagram Account) does not show link previews (links in its captions do not open). Untick it for this post, or post a photo.');
        $this->save(['link' => ['url' => self::PAGE], 'targets' => [['accountId' => $yt->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'YouTube (anee.io: Youtube Account) takes videos only, not a link. Untick it for this post.');
        // Pinterest pins the link's picture: fine with one ...
        $this->save(['link' => ['url' => self::PAGE], 'targets' => [['accountId' => $pin->id]]])->assertOk();
    }

    public function test_pinterest_cannot_pin_a_link_with_no_picture(): void
    {
        Http::fake(['example.com/*' => Http::response($this->html('<title>Plain page</title>'), 200, ['Content-Type' => 'text/html'])]);
        $pin = $this->account('pinterest', ['meta' => ['boardId' => 'b1']]);

        $this->save(['link' => ['url' => self::PAGE], 'targets' => [['accountId' => $pin->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'Pinterest (anee.io: Pinterest Account) pins a picture, and this link\'s page has no preview picture. Untick it for this post, or post a photo.');
    }

    public function test_a_link_post_carries_no_photos(): void
    {
        $this->pageWithTags();
        $fb = $this->account('facebook');
        $photo = $this->media('image', 900, ['width' => 1080, 'height' => 1350]);

        $this->save(['mediaIds' => [$photo->id], 'link' => ['url' => self::PAGE], 'targets' => [['accountId' => $fb->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'A link post has no photos or video: the link\'s preview is its picture. Take the files off, or take the link off.');
        $this->save(['link' => ['url' => self::PAGE], 'targets' => [['accountId' => $fb->id, 'mediaIds' => [$photo->id]]]])->assertStatus(422);
        $this->save(['link' => ['url' => 'http://192.168.1.1/'], 'targets' => [['accountId' => $fb->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'That address is on a private network, so it has no preview anyone else could see. Use a public web address.');
        $this->assertSame(0, StudioPost::count());
    }

    public function test_the_scheduler_page_offers_link_posts_text_only_and_custom(): void
    {
        $this->account('facebook');
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true); // "Write with AI" shows with a key

        $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk()
            ->assertSee('id="schLinkPane"', false)
            ->assertSee('data-mode="text"', false)
            ->assertSee('id="schCustom"', false)
            ->assertSee('id="schAiEmoji"', false)
            ->assertSee('id="schCaption" rows="7" placeholder="What do you want to say?" data-textstyle', false)
            ->assertSee('studio-textstyle.js', false)
            ->assertSee('studio-scheduler-link', false);
    }
}
