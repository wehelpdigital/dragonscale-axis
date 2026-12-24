<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioPostTarget;
use RuntimeException;

/**
 * Instagram carousels (2026-12-14), shared by MetaPlatform (Instagram through a
 * Page, graph.facebook.com) and InstagramLoginPlatform (graph.instagram.com):
 * the same three calls on either host, as Meta's content publishing guide says
 * (https://developers.facebook.com/docs/instagram-platform/content-publishing#carousel-posts):
 *
 *   1. one item container per photo: POST /{ig-user}/media image_url, is_carousel_item=true
 *      (no caption on the items);
 *   2. once every item is FINISHED, the carousel container: media_type=CAROUSEL,
 *      children=<the item ids, comma-separated>, caption;
 *   3. once that is FINISHED, media_publish with its id (the class's own ig_container step).
 *
 * The guide does not say the items must be FINISHED before step 2; waiting for
 * them costs one check and spares a refusal. 2 to
 * config('studio.platforms.instagram.images') items; every item is cropped to
 * the first one's shape by Instagram.
 *
 * 2026-12-24 (the user: "allow combination of image and video when creating a post"):
 * the items may be photos (JPEG) and videos together, as the guide allows: a video
 * item is media_type=VIDEO with video_url (Meta pulls it from the signed link, as it
 * does the photos), is_carousel_item=true; 3 seconds to
 * config('studio.platforms.instagram.mixVideoSeconds') long, at most IG_MAX_BYTES.
 * Videos take Instagram a while: the ig_items step waits until every item is FINISHED.
 *
 * The class gives graph(), isJpeg(), carouselError(), IG_MAX_BYTES and IG_MIN_SECONDS.
 */
trait InstagramCarousel
{
    /** Step 1: the item containers; the target then waits in "ig_items". */
    protected function startCarousel(StudioPostTarget $t, array $files, string $igUser, string $token): PublishResult
    {
        $max = (int) config('studio.platforms.instagram.images', 20);
        if (count($files) > $max) {
            throw new RuntimeException('Instagram takes at most ' . $max . ' photos and videos in one post; this one has ' . count($files) . '. Take some off and retry.');
        }
        $longest = (int) config('studio.platforms.instagram.mixVideoSeconds', 60);
        foreach ($files as $i => $f) {
            if ($f->kind === 'video') {
                $size = $this->fileSize($f);
                if ($size > self::IG_MAX_BYTES) {
                    throw new RuntimeException('Instagram takes videos of up to ' . round(self::IG_MAX_BYTES / 1048576) . ' MB; video ' . ($i + 1) . ' of this carousel is ' . round($size / 1048576) . ' MB. Export it at a lower quality and retry.');
                }
                $seconds = self::seconds($f);
                if ($seconds !== null && ($seconds < self::IG_MIN_SECONDS || ($longest > 0 && $seconds > $longest + 0.5))) {
                    throw new RuntimeException('Instagram takes videos of ' . self::IG_MIN_SECONDS . ' to ' . $longest . ' seconds in a carousel, and item ' . ($i + 1) . ' is ' . round($seconds, 1)
                        . ' s. Trim it in the editor (or give Instagram its own files without it) and retry.');
                }
            } elseif ($f->kind !== 'image') {
                throw new RuntimeException('Only photos and videos can go in an Instagram carousel (item ' . ($i + 1) . ' is ' . $f->kind . ').');
            } elseif (! $this->isJpeg($f)) {
                throw new RuntimeException('Instagram only takes JPEG photos through its API, and photo ' . ($i + 1) . ' of this carousel is ' . ($f->mime ?: 'not a JPEG')
                    . '. Export the photos as JPEG (.jpg) and schedule it again.');
            }
        }
        $children = [];
        foreach ($files as $i => $f) {
            $res = $this->http()->asForm()->post($this->graph() . '/' . $igUser . '/media', ($f->kind === 'video'
                ? ['media_type' => 'VIDEO', 'video_url' => $f->publicUrl()]
                : ['image_url' => $f->publicUrl()]) + [
                'is_carousel_item' => 'true',
                'access_token' => $token,
            ]);
            $id = (string) $res->json('id');
            if (! $res->successful() || $id === '') {
                throw $this->carouselError($res, 'Instagram would not take ' . ($f->kind === 'video' ? 'video' : 'photo') . ' ' . ($i + 1) . ' of ' . count($files) . ' of the carousel');
            }
            $children[] = $id;
            $this->stillWorking($t);
        }

        return PublishResult::processing(['step' => 'ig_items', 'children' => $children, 'igUserId' => $igUser], 10);
    }

    /** Step 2: every item ready, then the carousel container (published by the ig_container step). */
    protected function checkCarouselItems(StudioPostTarget $t, array $state, string $token): PublishResult
    {
        $children = array_values(array_filter(array_map('strval', (array) ($state['children'] ?? []))));
        $igUser = (string) (($state['igUserId'] ?? null) ?: $t->account->externalId);
        if (count($children) < 2) {
            throw new RuntimeException('The Studio lost track of this Instagram carousel. Check the account, then retry if it is not there.');
        }
        foreach ($children as $i => $id) {
            $res = $this->http()->get($this->graph() . '/' . $id, ['fields' => 'status_code,status', 'access_token' => $token]);
            if (! $res->successful()) {
                throw $this->carouselError($res, 'Instagram did not say how the carousel\'s photos and videos are doing');
            }
            $code = strtoupper((string) $res->json('status_code'));
            if ($code === 'ERROR' || $code === 'EXPIRED') {
                $why = (string) $res->json('status', '');

                throw new RuntimeException('Instagram could not use item ' . ($i + 1) . ' of the carousel (' . $code . ($why !== '' ? ': ' . $why : '')
                    . '). Photos must be JPEG, at most 8 MB, between 4:5 and 1.91:1; videos MP4 (H.264 + AAC), 3 to 60 seconds; fix it and retry.');
            }
            if ($code !== '' && $code !== 'FINISHED') {
                return PublishResult::processing($state, 15);
            }
        }

        $res = $this->http()->asForm()->post($this->graph() . '/' . $igUser . '/media', [
            'media_type' => 'CAROUSEL',
            'children' => implode(',', $children),
            'caption' => $t->captionText(),
            'access_token' => $token,
        ]);
        $container = (string) $res->json('id');
        if (! $res->successful() || $container === '') {
            throw $this->carouselError($res, 'Instagram would not make the carousel');
        }

        return PublishResult::processing(['step' => 'ig_container', 'containerId' => $container, 'igUserId' => $igUser, 'carousel' => count($children)], 10);
    }

    /** Instagram shows no link previews (2026-12-18): links in its captions do not open. */
    protected static function noLinkPosts(): RuntimeException
    {
        return new RuntimeException('Instagram does not show link previews: links in its captions do not open. Take Instagram off this post, or post a photo.');
    }

    /** Instagram takes no post with words only. */
    protected static function noWordsOnly(): RuntimeException
    {
        return new RuntimeException('Instagram needs a photo or a video: it does not take a post with words only. Add a photo, or take Instagram off this post.');
    }
}
