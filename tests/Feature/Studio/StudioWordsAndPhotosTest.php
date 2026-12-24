<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Services\Studio\StudioPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * 2026-12-14, the user: "In studio, i can't create a post with just text, or
 * multiple images." Every driver publishes what the target's file list gives:
 * none = words only, several photos = that platform's album / carousel, the
 * way each platform's API documents it. Platforms that cannot take one say so
 * plainly before anything is sent.
 */
class StudioWordsAndPhotosTest extends StudioTestCase
{
    private const WORDS = "Plant before the rains.\n\nWater at dusk, not at noon.";

    protected function setUp(): void
    {
        parent::setUp();

        // the platforms pull photos from a signed link; the real route lives in routes/web.php
        if (! Route::has('studio-public-media')) {
            Route::get('/studio-public-media/{id}/{name}', fn () => 'file')->name('studio-public-media');
            Route::getRoutes()->refreshNameLookups();
        }
        StudioSetting::put('links.enabled', '0'); // captions go out as written
    }

    /** A post due a minute ago with these files (none = words only), going to each account. */
    private function due(array $files, array $accounts, string $caption = self::WORDS, array $options = []): StudioPost
    {
        $ids = array_map(fn (StudioMedia $m) => $m->id, $files);
        $post = StudioPost::create([
            'usersId' => $this->admin()->id, 'brandId' => $this->brand()->id,
            'mediaId' => $ids[0] ?? null, 'mediaIds' => $ids ?: null,
            'caption' => $caption, 'scheduledAt' => now('Asia/Manila')->subMinute(), 'status' => 'scheduled', 'delete_status' => 'active',
        ]);
        foreach ($accounts as $a) {
            StudioPostTarget::create(['postId' => $post->id, 'accountId' => $a->id, 'platform' => $a->platform, 'status' => 'scheduled',
                'options' => $options[$a->platform] ?? [], 'scheduledAt' => now('Asia/Manila')->subMinute(), 'delete_status' => 'active']);
        }

        return $post;
    }

    private function target(StudioPost $post, string $platform): StudioPostTarget
    {
        return StudioPostTarget::where('postId', $post->id)->where('platform', $platform)->firstOrFail();
    }

    private function photos(int $n, array $over = []): array
    {
        return array_map(fn ($i) => $this->media('image', 700, array_merge(['name' => 'photo' . $i . '.jpg'], $over)), range(1, $n));
    }

    private function facebook(): StudioAccount
    {
        return $this->account('facebook', ['externalId' => '111', 'accessToken' => 'page-token', 'meta' => ['pageId' => '111']]);
    }

    private function instagram(): StudioAccount
    {
        return $this->account('instagram', ['externalId' => '1789', 'accessToken' => 'page-token', 'meta' => ['pageId' => '111']]);
    }

    // ------------------------------------------------------------------
    // Facebook Page

    public function test_a_facebook_page_post_with_words_only_goes_to_the_feed(): void
    {
        $post = $this->due([], [$this->facebook()]);
        Http::fake(['graph.facebook.com/v27.0/111/feed' => Http::response(['id' => '111_222'])]);

        StudioPublisher::publishDue();

        $t = $this->target($post, 'facebook');
        $this->assertSame(['published', '111_222', 'https://www.facebook.com/111_222'], [$t->status, $t->externalId, $t->externalUrl]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/111/feed') && $r['message'] === self::WORDS && ! isset($r['attached_media']));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/photos'));
        $this->assertSame('published', $post->fresh()->status);
    }

    public function test_several_photos_on_a_facebook_page_are_one_post_with_attached_photos(): void
    {
        $files = $this->photos(3);
        $post = $this->due($files, [$this->facebook()]);
        $n = 0;
        Http::fake([
            'graph.facebook.com/v27.0/111/photos' => function () use (&$n) {
                $n++;

                return Http::response(['id' => 'ph-' . $n]);
            },
            'graph.facebook.com/v27.0/111/feed' => Http::response(['id' => '111_333']),
        ]);

        StudioPublisher::publishDue();

        $this->assertSame(['published', '111_333'], [$this->target($post, 'facebook')->status, $this->target($post, 'facebook')->externalId]);
        $uploads = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/111/photos'))->values();
        $this->assertCount(3, $uploads);
        foreach ($uploads as $i => $r) {
            $this->assertSame('false', $r['published'], 'unpublished: they only show inside the post');
            $this->assertStringContainsString('/studio-public/' . $files[$i]->id . '/', $r['url'], 'in order');
        }
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/111/feed') && $r['message'] === self::WORDS
            && $r['attached_media'] === ['{"media_fbid":"ph-1"}', '{"media_fbid":"ph-2"}', '{"media_fbid":"ph-3"}']);
    }

    // ------------------------------------------------------------------
    // Instagram

    public function test_several_photos_on_instagram_are_a_carousel(): void
    {
        $post = $this->due($this->photos(2), [$this->instagram()]);
        $items = 0;
        Http::fake([
            'graph.facebook.com/v27.0/1789/media_publish' => Http::response(['id' => 'ig-77']),
            'graph.facebook.com/v27.0/1789/media' => function (Request $r) use (&$items) {
                if (($r['media_type'] ?? '') === 'CAROUSEL') {
                    return Http::response(['id' => 'car-1']);
                }
                $items++;

                return Http::response(['id' => 'item-' . $items]);
            },
            'graph.facebook.com/v27.0/item-1*' => Http::response(['status_code' => 'FINISHED']),
            'graph.facebook.com/v27.0/item-2*' => Http::sequence()->push(['status_code' => 'IN_PROGRESS'])->push(['status_code' => 'FINISHED']),
            'graph.facebook.com/v27.0/car-1*' => Http::response(['status_code' => 'FINISHED']),
            'graph.facebook.com/v27.0/ig-77*' => Http::response(['permalink' => 'https://www.instagram.com/p/Ccar/', 'id' => 'ig-77']),
        ]);

        StudioPublisher::publishDue();

        $t = $this->target($post, 'instagram');
        $this->assertSame(['processing', 'ig_items', ['item-1', 'item-2']], [$t->status, $t->processing['step'], $t->processing['children']]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/1789/media') && $r['is_carousel_item'] === 'true' && ! isset($r['caption']));

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing(); // item 2 still in progress: no carousel yet
        Http::assertNotSent(fn (Request $r) => ($r['media_type'] ?? '') === 'CAROUSEL');

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing(); // the items are ready: the carousel container
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/1789/media') && ($r['media_type'] ?? '') === 'CAROUSEL'
            && $r['children'] === 'item-1,item-2' && $r['caption'] === self::WORDS);

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing(); // the carousel is ready: published
        $t = $t->fresh();
        $this->assertSame(['published', 'ig-77', 'https://www.instagram.com/p/Ccar/'], [$t->status, $t->externalId, $t->externalUrl]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'media_publish') && $r['creation_id'] === 'car-1');
    }

    /** 2026-12-24: photos and videos together in one Instagram carousel; a video item is media_type VIDEO with its video_url. */
    public function test_photos_and_videos_together_on_instagram_are_one_carousel(): void
    {
        [$a, $b] = $this->photos(2);
        $clip = $this->media('video', 900, ['durationMs' => 20000]);
        $post = $this->due([$a, $clip, $b], [$this->instagram()]);
        $items = 0;
        Http::fake([
            'graph.facebook.com/v27.0/1789/media_publish' => Http::response(['id' => 'ig-78']),
            'graph.facebook.com/v27.0/1789/media' => function (Request $r) use (&$items) {
                if (($r['media_type'] ?? '') === 'CAROUSEL') {
                    return Http::response(['id' => 'car-2']);
                }
                $items++;

                return Http::response(['id' => 'item-' . $items]);
            },
            'graph.facebook.com/v27.0/item-*' => Http::response(['status_code' => 'FINISHED']),
            'graph.facebook.com/v27.0/car-2*' => Http::response(['status_code' => 'FINISHED']),
            'graph.facebook.com/v27.0/ig-78*' => Http::response(['permalink' => 'https://www.instagram.com/p/Cmix/', 'id' => 'ig-78']),
        ]);

        StudioPublisher::publishDue();

        $t = $this->target($post, 'instagram');
        $this->assertSame(['processing', 'ig_items', ['item-1', 'item-2', 'item-3']], [$t->status, $t->processing['step'], $t->processing['children']], (string) $t->lastError);
        $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/1789/media'))->values();
        $this->assertSame([null, 'VIDEO', null], $sent->map(fn (Request $r) => $r['media_type'] ?? null)->all());
        $this->assertStringContainsString('/studio-public/' . $clip->id . '/', (string) $sent[1]['video_url']);
        $this->assertArrayNotHasKey('image_url', $sent[1]->data());
        $this->assertStringContainsString('/studio-public/' . $b->id . '/', (string) $sent[2]['image_url']);

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        Http::assertSent(fn (Request $r) => ($r['media_type'] ?? '') === 'CAROUSEL' && $r['children'] === 'item-1,item-2,item-3');
        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        $this->assertSame(['published', 'https://www.instagram.com/p/Cmix/'], [$t->fresh()->status, $t->fresh()->externalUrl]);
    }

    /** A carousel's video may be 60 s at most (a single Instagram video: 15 min). */
    public function test_a_long_video_in_an_instagram_carousel_is_refused(): void
    {
        $long = $this->due([$this->photos(1)[0], $this->media('video', 900, ['durationMs' => 75000])], [$this->instagram()]);
        $alone = $this->due([$this->media('video', 900, ['durationMs' => 75000])], [$this->instagram()]);
        Http::fake(['*' => Http::response(['id' => 'x-1'])]);

        StudioPublisher::publishDue();

        $this->assertSame('The video is 75 s long; Instagram takes at most 60 s in a post with several files. Trim it in the editor and retry.', $this->target($long, 'instagram')->lastError);
        $this->assertNotSame('failed', $this->target($alone, 'instagram')->status, (string) $this->target($alone, 'instagram')->lastError);
    }

    public function test_instagram_and_pinterest_refuse_words_only_before_anything_is_sent(): void
    {
        $post = $this->due([], [$this->instagram(), $this->account('pinterest'), $this->account('tiktok'), $this->account('youtube')]);
        Http::fake();

        StudioPublisher::publishDue();

        $this->assertSame('Instagram needs a photo or a video: it does not take a post with words only. Add a photo, or take Instagram off this post.',
            $this->target($post, 'instagram')->lastError);
        $this->assertStringStartsWith('Pinterest needs a photo or a video', $this->target($post, 'pinterest')->lastError);
        $this->assertStringStartsWith('TikTok needs a video: it does not take a post with words only. Add a video,', $this->target($post, 'tiktok')->lastError);
        $this->assertStringStartsWith('YouTube needs a video', $this->target($post, 'youtube')->lastError);
        $this->assertSame('failed', $post->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_an_instagram_carousel_takes_jpeg_photos_only(): void
    {
        $png = $this->media('image', 700, ['mime' => 'image/png', 'name' => 'card.png']);
        $post = $this->due([$this->photos(1)[0], $png], [$this->instagram()]);
        Http::fake();

        StudioPublisher::publishDue();

        $this->assertStringContainsString('photo 2 of this carousel is image/png', $this->target($post, 'instagram')->lastError);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // What the publisher refuses for every platform

    public function test_a_video_among_several_files_or_too_many_photos_is_refused(): void
    {
        $fb = $this->facebook();
        $mixed = $this->due([$this->photos(1)[0], $this->media('video', 900)], [$fb]);
        $tooMany = $this->due($this->photos(11), [$fb]);
        $empty = $this->due([], [$fb], '   ');
        Http::fake();

        StudioPublisher::publishDue();

        $this->assertStringStartsWith('Facebook Page takes photos or one video in a post, not both together. Edit the post and pick what goes to Facebook Page in step 4', $this->target($mixed, 'facebook')->lastError);
        $this->assertSame('Facebook Page takes at most 10 photos in one post; this one has 11. Take some off (or give Facebook Page its own set) and retry.',
            $this->target($tooMany, 'facebook')->lastError);
        $this->assertStringStartsWith('This post has no photo, no video and no words.', $this->target($empty, 'facebook')->lastError);
        Http::assertNothingSent();
    }

    public function test_a_platform_uses_its_own_files_when_it_has_them(): void
    {
        $fb = $this->facebook();
        [$a, $b, $own] = $this->photos(3);
        $post = $this->due([$a, $b], [$fb]);
        $this->target($post, 'facebook')->update(['mediaIds' => [$own->id]]);
        Http::fake(['graph.facebook.com/v27.0/111/photos' => Http::response(['id' => 'ph-9', 'post_id' => '111_9'])]);

        StudioPublisher::publishDue();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/111/photos') && str_contains((string) $r['url'], '/studio-public/' . $own->id . '/'));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/111/feed'));
        $this->assertSame('published', $this->target($post, 'facebook')->status);
    }

    public function test_a_file_taken_out_of_the_library_stops_the_post_with_a_plain_message(): void
    {
        [$a, $b] = $this->photos(2);
        $post = $this->due([$a, $b], [$this->facebook()]);
        $b->update(['delete_status' => 'deleted']);
        Http::fake();

        StudioPublisher::publishDue();

        $this->assertSame('A photo of this post is no longer in the library. Pick the photos again and retry.', $this->target($post, 'facebook')->lastError);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // LinkedIn

    public function test_a_linkedin_post_with_words_only_has_no_content(): void
    {
        $li = $this->account('linkedin', ['externalId' => 'abc123', 'accessToken' => 'li-token']);
        $post = $this->due([], [$li]);
        Http::fake(['api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:51'])]);

        StudioPublisher::publishDue();

        $t = $this->target($post, 'linkedin');
        $this->assertSame(['published', 'urn:li:share:51'], [$t->status, $t->externalId]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/posts') && $r['author'] === 'urn:li:person:abc123'
            && str_contains((string) $r['commentary'], 'Plant before the rains') && ! isset($r['content']) && $r['lifecycleState'] === 'PUBLISHED');
    }

    public function test_several_photos_on_linkedin_are_a_multi_image_post(): void
    {
        $li = $this->account('linkedin', ['externalId' => 'abc123', 'accessToken' => 'li-token']);
        $post = $this->due($this->photos(3), [$li]);
        $n = 0;
        Http::fake([
            'api.linkedin.com/rest/images?action=initializeUpload' => function () use (&$n) {
                $n++;

                return Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/img' . $n, 'image' => 'urn:li:image:I' . $n]]);
            },
            'www.linkedin.com/dms-uploads/*' => Http::response('', 201),
            'api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:52']),
        ]);

        StudioPublisher::publishDue();

        $this->assertSame('published', $this->target($post, 'linkedin')->status, (string) $this->target($post, 'linkedin')->lastError);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/posts')
            && $r['content'] === ['multiImage' => ['images' => [['id' => 'urn:li:image:I1'], ['id' => 'urn:li:image:I2'], ['id' => 'urn:li:image:I3']]]]);
        $this->assertSame(3, collect(Http::recorded())->filter(fn ($p) => $p[0]->method() === 'PUT' && str_contains($p[0]->url(), 'dms-uploads'))->count());
    }

    // ------------------------------------------------------------------
    // Pinterest

    public function test_several_photos_on_pinterest_are_a_carousel_pin(): void
    {
        $board = $this->account('pinterest', ['externalId' => '5551', 'accessToken' => 'pina-token', 'tokenExpiresAt' => now('Asia/Manila')->addDays(20),
            'meta' => ['boardName' => 'Farm tips', 'privacy' => 'PUBLIC', 'public' => true, 'userId' => '99', 'sandbox' => false]]);
        $files = $this->photos(3);
        $post = $this->due($files, [$board], 'Soil test tips for small farms #farm');
        Http::fake(['api.pinterest.com/v5/pins' => Http::response(['id' => '9100', 'board_id' => '5551'], 201)]);

        StudioPublisher::publishDue();

        $this->assertSame(['published', '9100'], [$this->target($post, 'pinterest')->status, $this->target($post, 'pinterest')->externalId]);
        Http::assertSent(function (Request $r) use ($files) {
            $src = $r['media_source'] ?? [];

            return str_ends_with($r->url(), '/v5/pins') && $r['board_id'] === '5551'
                && $src['source_type'] === 'multiple_image_urls' && $src['index'] === 0 && count($src['items']) === 3
                && str_contains($src['items'][2]['url'], '/studio-public/' . $files[2]->id . '/');
        });

        // more than five: refused before anything is sent
        $six = $this->due($this->photos(6), [$board]);
        StudioPublisher::publishDue();
        $this->assertStringStartsWith('Pinterest takes at most 5 photos in one post', $this->target($six, 'pinterest')->lastError);
    }

    // ------------------------------------------------------------------
    // X (turned off in Studio; its driver still knows both)

    public function test_x_posts_words_only_and_several_photos(): void
    {
        $this->xOn();
        $x = $this->account('x', ['accessToken' => 'x-token', 'tokenExpiresAt' => now('Asia/Manila')->addDay()]);
        $words = $this->due([], [$x], 'Salpakan Tactics! is out');
        $photos = $this->due($this->photos(2), [$x], 'Two cards');
        $n = 0;
        Http::fake([
            'api.x.com/2/media/upload' => function () use (&$n) {
                $n++;

                return Http::response(['data' => ['id' => 'pm-' . $n]]);
            },
            'api.x.com/2/tweets' => Http::sequence()->push(['data' => ['id' => '1901']], 201)->push(['data' => ['id' => '1902']], 201),
        ]);

        StudioPublisher::publishDue();

        $this->assertSame(['published', '1901'], [$this->target($words, 'x')->status, $this->target($words, 'x')->externalId]);
        $this->assertSame(['published', '1902'], [$this->target($photos, 'x')->status, $this->target($photos, 'x')->externalId]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/2/tweets') && $r['text'] === 'Salpakan Tactics! is out' && ! isset($r['media']));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/2/tweets') && $r['text'] === 'Two cards' && $r['media'] === ['media_ids' => ['pm-1', 'pm-2']]);
    }
}
