<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioMedia;
use App\Models\StudioPostTarget;
use App\Services\Studio\StudioExtensionPosts;
use RuntimeException;

/**
 * Platforms with no usable API, posted by the "DS AXIS Facebook Sharer" Chrome
 * extension in the admin's own signed-in Chrome (2026-12-09):
 *
 *   fbprofile  the admin's own Facebook profile (Meta removed profile posting
 *              from its API in 2018): "What's on your mind?" > the photo or
 *              video (several photos, or none: words only, since 2026-12-14)
 *              > the caption > Post
 *   reddit     a subreddit, or the Reddit account's own profile (u_<name>):
 *              www.reddit.com's submit page (Reddit's API needs Reddit's own
 *              approval since 2023): text, one picture, or a gallery of several
 *              (2026-12-14). Until 2026-12-15 (extension 1.7.0) text and one
 *              picture went on old.reddit.com's form, which Reddit has since
 *              closed to most accounts ("forbidden")
 *   tiktok     (2026-12-26) a TikTok account added "through the extension"
 *              (meta.app extension; StudioPlatforms::forAccount): one video on
 *              TikTok Studio's upload page (TikTok's API needs an audited app
 *              before its posts can be public). TikTok accounts signed in with
 *              TikTok's API keep TiktokPlatform
 *
 * There is nothing to sign in to: an account is added on Studio > Settings
 * (StudioExtensionPosts::addAccount). publish() only queues the target
 * ("processing", step "waiting"); the extension asks for it
 * (/api/studio-share/v1/next, StudioExtensionPosts::dueTask), posts it and
 * reports back, and check() turns that report into published or failed.
 */
class ExtensionPlatform extends StudioPlatform
{
    /** Nothing to set up on Settings > Platform apps: the extension's key is enough. */
    public function configured(): bool
    {
        return true;
    }

    public function label(): string
    {
        return 'the DS AXIS Facebook Sharer extension';
    }

    public function authorizeUrl(string $state, string $redirect, ?string $codeChallenge = null): string
    {
        throw new RuntimeException(self::noSignIn());
    }

    public function connect(string $code, string $redirect, ?string $verifier = null): array
    {
        throw new RuntimeException(self::noSignIn());
    }

    public static function noSignIn(): string
    {
        return 'Your Facebook profile and Reddit are posted by the DS AXIS Facebook Sharer Chrome extension in your own signed-in Chrome, '
            . 'so there is nothing to sign in to here. Add "My Facebook profile" or a subreddit in Studio > Settings, '
            . 'and keep the extension connected (Studio > Settings > Share to my Facebook profile).';
    }

    /**
     * Checks the post fits (file kind and size, a Reddit title, the Reddit gaps)
     * and queues it for the extension. Never posts anything itself.
     */
    public function publish(StudioPostTarget $t, ?StudioMedia $m): PublishResult
    {
        StudioExtensionPosts::checkFits($t, $m);
        if ($t->platform === 'reddit') {
            $hold = StudioExtensionPosts::runHold($t, self::now());
            if ($hold !== null) {
                throw new RuntimeException($hold);
            }
        }

        // 2026-12-18: a Retry of a post an earlier try may have posted (StudioPublisher::retry): looked for first
        return PublishResult::processing(StudioExtensionPosts::queuedState(! empty(((array) $t->processing)['lookFirst'])), StudioExtensionPosts::CHECK_SECONDS);
    }

    /**
     * What the extension reported: done (the post's link), failed (its reason;
     * never retried by the publisher: the admin presses Retry), or still waiting.
     */
    public function check(StudioPostTarget $t): PublishResult
    {
        $p = (array) $t->processing;
        $step = (string) ($p['step'] ?? 'waiting');
        if ($step === 'done') {
            $id = trim((string) ($p['externalId'] ?? ''));

            return PublishResult::done($id !== '' ? $id : 'ext-' . $t->id, isset($p['url']) ? (string) $p['url'] : null);
        }
        if ($step === 'failed') {
            $reason = trim((string) ($p['reason'] ?? ''));

            throw new RuntimeException($reason !== '' ? $reason : 'The Chrome extension could not post it. Press Retry to try again.');
        }

        // nothing written back: the state is the extension's (StudioExtensionPosts)
        return PublishResult::processing([], StudioExtensionPosts::CHECK_SECONDS);
    }
}
