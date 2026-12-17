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
 * them costs one check and spares a refusal. Photos only (JPEG), 2 to
 * config('studio.platforms.instagram.images') of them; every photo is cropped to
 * the first one's shape by Instagram.
 *
 * The class gives graph(), isJpeg() and carouselError().
 */
trait InstagramCarousel
{
    /** Step 1: the item containers; the target then waits in "ig_items". */
    protected function startCarousel(StudioPostTarget $t, array $files, string $igUser, string $token): PublishResult
    {
        self::photosOnly($files, (int) config('studio.platforms.instagram.images', 20), 'Instagram');
        foreach ($files as $i => $f) {
            if (! $this->isJpeg($f)) {
                throw new RuntimeException('Instagram only takes JPEG photos through its API, and photo ' . ($i + 1) . ' of this carousel is ' . ($f->mime ?: 'not a JPEG')
                    . '. Export the photos as JPEG (.jpg) and schedule it again.');
            }
        }
        $children = [];
        foreach ($files as $i => $f) {
            $res = $this->http()->asForm()->post($this->graph() . '/' . $igUser . '/media', [
                'image_url' => $f->publicUrl(),
                'is_carousel_item' => 'true',
                'access_token' => $token,
            ]);
            $id = (string) $res->json('id');
            if (! $res->successful() || $id === '') {
                throw $this->carouselError($res, 'Instagram would not take photo ' . ($i + 1) . ' of ' . count($files) . ' of the carousel');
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
                throw $this->carouselError($res, 'Instagram did not say how the carousel\'s photos are doing');
            }
            $code = strtoupper((string) $res->json('status_code'));
            if ($code === 'ERROR' || $code === 'EXPIRED') {
                $why = (string) $res->json('status', '');

                throw new RuntimeException('Instagram could not use photo ' . ($i + 1) . ' of the carousel (' . $code . ($why !== '' ? ': ' . $why : '')
                    . '). Photos must be JPEG, at most 8 MB, between 4:5 and 1.91:1; fix it and retry.');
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
