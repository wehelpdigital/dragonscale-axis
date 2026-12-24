<?php

namespace App\Services\Studio;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Services\Studio\Platforms\PublishResult;
use App\Services\Studio\Platforms\StudioPlatform;
use App\Services\Studio\Platforms\StudioPlatforms;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Sends Studio posts out, one target (account) at a time, from studio:run
 * every minute:
 *
 *   publishDue()       targets whose time has come: upload and publish
 *   checkProcessing()  targets a platform is still working on (an Instagram
 *                      container, a TikTok upload, a LinkedIn or X video)
 *
 * A target is claimed with one conditional update (scheduled -> publishing),
 * so two runs can never send it twice. A platform that is down or busy is
 * tried again after 5, then 10 minutes; a refusal fails at once with the
 * platform's own words. A run that dies half-way leaves the target
 * "publishing"; after 20 minutes it is failed, because nobody knows whether
 * it went out. Processing that has not finished after 2 hours is given up.
 */
class StudioPublisher
{
    public const MAX_ATTEMPTS = 3;

    public const STUCK_MINUTES = 20;

    public const PROCESSING_MINUTES = 120;

    /** A processing check holds the target this long, so two runs do not check it together. */
    public const LEASE_MINUTES = 5;

    /** Publishes due targets; returns how many went out (published, or handed to the platform to process). */
    public static function publishDue(int $limit = 10): int
    {
        self::recoverStuck();

        $now = self::now();
        $due = StudioPostTarget::active()
            ->where('status', 'scheduled')
            ->whereNotNull('scheduledAt')
            ->where('scheduledAt', '<=', $now)
            ->whereHas('post', fn ($q) => $q->where('delete_status', 'active')->whereNotIn('status', ['draft', 'canceled']))
            ->orderBy('scheduledAt')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $sent = 0;
        foreach ($due as $target) {
            $claimed = StudioPostTarget::whereKey($target->id)->where('status', 'scheduled')->update(['status' => 'publishing', 'updated_at' => self::now()]);
            if ($claimed !== 1) {
                continue;
            }
            $target->refresh();
            if (self::publishTarget($target)) {
                $sent++;
            }
        }

        return $sent;
    }

    /** Asks the platforms about targets still processing; returns how many are now published. */
    public static function checkProcessing(int $limit = 20): int
    {
        $now = self::now();
        $due = StudioPostTarget::active()
            ->where('status', 'processing')
            ->where(fn ($q) => $q->whereNull('nextCheckAt')->orWhere('nextCheckAt', '<=', $now))
            ->orderBy('nextCheckAt')
            ->limit($limit)
            ->get();

        $done = 0;
        foreach ($due as $target) {
            $claimed = StudioPostTarget::whereKey($target->id)
                ->where('status', 'processing')
                ->where(fn ($q) => $q->whereNull('nextCheckAt')->orWhere('nextCheckAt', '<=', $now))
                ->update(['nextCheckAt' => $now->copy()->addMinutes(self::LEASE_MINUTES)]);
            if ($claimed !== 1) {
                continue;
            }
            $target->refresh();
            if (self::checkTarget($target)) {
                $done++;
            }
        }

        return $done;
    }

    /**
     * Publishes one target now. It must be claimed ("publishing"); a
     * "scheduled" one is claimed here. True when it went out (published, or
     * the platform has it and is processing it).
     */
    public static function publishTarget(StudioPostTarget $t): bool
    {
        if ($t->status === 'scheduled') {
            $claimed = StudioPostTarget::whereKey($t->id)->where('status', 'scheduled')->update(['status' => 'publishing', 'updated_at' => self::now()]);
            if ($claimed !== 1) {
                return false;
            }
            $t->refresh();
        } elseif ($t->status !== 'publishing') {
            return false;
        }

        $account = null;
        $reached = false;
        try {
            $post = $t->post;
            if (! $post || $post->delete_status !== 'active') {
                throw new RuntimeException('This post was deleted.');
            }
            $account = $t->account;
            if (! $account || $account->delete_status !== 'active') {
                throw new RuntimeException('The account this was going to was removed. Connect it again and add it to the post.');
            }
            if (StudioPlatforms::isOff((string) $t->platform)) {
                throw new RuntimeException(self::label($t->platform) . ' is turned off in Studio, so this was not posted.');
            }
            $t->setRelation('post', $post);
            self::trackLinks($t);
            // 2026-12-14: the files this platform posts (its own finished files, else the post's): none = words only, several = an album / carousel
            $files = self::validate($t);

            $platform = StudioPlatforms::forAccount($account);
            $reached = true;
            $platform->refreshIfNeeded($account);
            $result = $platform->publish($t, $files[0] ?? null);

            self::store($t, $result, true);
            self::accountWorked($account);

            return true;
        } catch (Throwable $e) {
            self::publishFailed($t, $e, $reached ? $account : null);

            return false;
        } finally {
            self::rollUp($t);
        }
    }

    /** Asks the platform once how a processing target is doing; true when it is now published. */
    public static function checkTarget(StudioPostTarget $t): bool
    {
        if ($t->status !== 'processing') {
            return false;
        }
        $now = self::now();
        // 2026-12-09: a Facebook profile / Reddit post waits for the Chrome extension (Chrome may be closed): 12 hours, not 2
        $extension = StudioExtensionPosts::isTarget($t);
        $overdue = $extension ? StudioExtensionPosts::overdue($t, $now) : self::since($t)->lte($now->copy()->subMinutes(self::PROCESSING_MINUTES));
        $account = $t->account;
        $label = self::label($t->platform);

        try {
            if (! $account || $account->delete_status !== 'active') {
                throw new RuntimeException('The account was removed while ' . $label . ' was still processing the post. Check ' . $label . ' to see whether it went out.');
            }
            $platform = StudioPlatforms::forAccount($account);
            $platform->refreshIfNeeded($account);
            $result = $platform->check($t);

            if ($result->isDone()) {
                self::store($t, $result, false);
                self::accountWorked($account);

                return true;
            }
            if ($overdue) {
                throw new RuntimeException($extension ? StudioExtensionPosts::overdueMessage($t) : $label . ' was still processing the video after ' . (self::PROCESSING_MINUTES / 60)
                    . ' hours, so the Studio stopped waiting. Check ' . $label . ' (it may still appear) before retrying.');
            }
            if ($extension) {
                // its state is the extension's (StudioExtensionPosts): never written back from here; what the last try said is shown
                $t->forceFill(['nextCheckAt' => $now->copy()->addSeconds($result->checkInSeconds), 'lastError' => self::cut(StudioExtensionPosts::note($t))])->save();

                return false;
            }
            $t->forceFill([
                'processing' => array_merge((array) $t->processing, $result->state),
                'nextCheckAt' => $now->copy()->addSeconds($result->checkInSeconds),
                'lastError' => null,
            ])->save();

            return false;
        } catch (Throwable $e) {
            $message = self::message($e, $label);
            if (self::transient($e) && ! $overdue) {
                // Still waiting: look again in a couple of minutes.
                $t->forceFill(['nextCheckAt' => $now->copy()->addMinutes(2), 'lastError' => self::cut('Still waiting: ' . $message)])->save();
            } else {
                $t->forceFill(['status' => 'failed', 'nextCheckAt' => null, 'lastError' => self::cut($message)])->save();
                if ($account) {
                    self::accountFailed($account, $e, $message);
                }
                self::logUnexpected($e, $t);
            }

            return false;
        } finally {
            self::rollUp($t);
        }
    }

    /**
     * Puts a failed target back in the queue, due now. 2026-12-18: a Facebook profile / Reddit post
     * an earlier try may have posted is marked lookFirst, so the extension looks for it before posting.
     */
    public static function retry(StudioPostTarget $t): bool
    {
        $now = self::now();
        $look = StudioExtensionPosts::lookFirst($t);
        $n = StudioPostTarget::whereKey($t->id)->where('status', 'failed')->update([
            'status' => 'scheduled',
            'scheduledAt' => $now,
            'attempts' => 0,
            'lastError' => null,
            'processing' => $look ? json_encode(['lookFirst' => true]) : null,
            'nextCheckAt' => null,
            'externalId' => null,
            'externalUrl' => null,
            'publishedAt' => null,
            'updated_at' => $now,
        ]);
        if ($n !== 1) {
            return false;
        }
        $t->refresh();
        self::rollUp($t);

        return true;
    }

    /** Fails targets left "publishing" by a run that died; returns how many. */
    public static function recoverStuck(): int
    {
        $cutoff = self::now()->subMinutes(self::STUCK_MINUTES);
        $count = 0;
        foreach (StudioPostTarget::active()->where('status', 'publishing')->where('updated_at', '<', $cutoff)->get() as $t) {
            $label = self::label($t->platform);
            $n = StudioPostTarget::whereKey($t->id)->where('status', 'publishing')->where('updated_at', '<', $cutoff)->update([
                'status' => 'failed',
                'lastError' => 'Publishing stopped half-way (the server was interrupted). Check ' . $label . ' before retrying, so it does not go out twice.',
            ]);
            if ($n === 1) {
                $count++;
                self::rollUp($t);
            }
        }

        return $count;
    }

    // ------------------------------------------------------------------

    /**
     * The caption as it goes out (2026-12-04): each link a short link that
     * counts the clicks, company-website links with UTM codes (StudioLinks;
     * Studio > Settings > Links). Saved as publishedCaption, which
     * captionText() returns, so the platform call, the length check and a
     * later processing step (X posts the text after the video is ready) all
     * use the same words. Always made again from the written caption, so a
     * retry after an edit sends the new words. A tracked caption that would
     * pass the platform's limit when the written one does not, or any error
     * here, sends the written caption: links are never a reason a post fails.
     */
    private static function trackLinks(StudioPostTarget $t): void
    {
        if (! StudioLinks::installed()) {
            return;
        }
        $sent = null;
        try {
            if (StudioLinks::enabled()) {
                $written = $t->writtenCaption();
                $tracked = StudioLinks::trackCaption($written, $t);
                $max = (int) config('studio.platforms.' . $t->platform . '.captionMax', 0);
                $tooLong = $max > 0 && mb_strlen($tracked) > $max && mb_strlen($written) <= $max;
                if ($tracked !== $written && ! $tooLong) {
                    $sent = $tracked;
                }
            }
        } catch (Throwable $e) {
            Log::warning('Studio links: the caption went out without short links', ['targetId' => $t->id, 'error' => $e->getMessage()]);
            $sent = null;
        }
        if ($t->publishedCaption === $sent) {
            return;
        }
        try {
            $t->forceFill(['publishedCaption' => $sent])->save();
        } catch (Throwable $e) {
            Log::warning('Studio links: could not save the caption as sent', ['targetId' => $t->id, 'error' => $e->getMessage()]);
            $t->publishedCaption = null;
        }
    }

    /**
     * What can be known before calling the platform: the files (none = a words-only
     * post, several = photos only, up to the platform's most), their kinds, the
     * caption, the length. Returns the files in order.
     *
     * @return list<StudioMedia>
     */
    private static function validate(StudioPostTarget $t): array
    {
        $info = (array) config('studio.platforms.' . $t->platform, []);
        if ($info === []) {
            throw new RuntimeException('The Studio cannot post to "' . $t->platform . '".');
        }
        $label = (string) ($info['label'] ?? $t->platform);

        $ids = $t->mediaIdList();
        $rows = $ids ? StudioMedia::whereIn('id', $ids)->get()->keyBy('id') : collect();
        $files = [];
        foreach ($ids as $id) {
            $m = $rows->get($id);
            if (! $m || $m->delete_status !== 'active' || $m->status !== 'ready' || ! $m->path) {
                throw new RuntimeException(count($ids) > 1
                    ? 'A photo of this post is no longer in the library. Pick the photos again and retry.'
                    : 'The video or photo of this post is no longer in the library. Pick another one and retry.');
            }
            if (! in_array($m->kind, ['video', 'image'], true)) {
                throw new RuntimeException('Only a video or a photo can be posted (this file is ' . $m->kind . ').');
            }
            if (empty($info[$m->kind])) {
                // 2026-12-24: photos and videos together, and this platform takes one of the kinds: its own pick in step 4
                $other = $m->kind === 'image' ? 'video' : 'image';
                if (! empty($info[$other]) && $rows->contains(fn (StudioMedia $r) => $r->kind === $other)) {
                    throw new RuntimeException($label . ' takes ' . ($other === 'image' ? 'photos' : 'videos') . ' only, and this post has photos and videos together. Edit the post and pick what goes to ' . $label . ' in step 4 (Finish for each), then retry.');
                }

                throw new RuntimeException($label . ' does not take ' . ($m->kind === 'image' ? 'photos' : 'videos') . ' from the Studio. Take ' . $label . ' off this post, or post a ' . ($m->kind === 'image' ? 'video' : 'photo') . ' to it.');
            }
            $files[] = $m;
        }

        $caption = $t->captionText();
        $link = $files === [] ? $t->linkData() : null;
        if ($link) {
            // a link post (2026-12-18): no file, the link's preview card (its words may be empty)
            $takes = $info['link'] ?? false;
            if (! $takes) {
                if (empty($info['image'])) {
                    throw new RuntimeException($label . ' needs a video: it does not take a link post. Add a video, or take ' . $label . ' off this post.');
                }

                throw new RuntimeException($label . ' does not show link previews: links in its captions do not open. Take ' . $label . ' off this post, or post a photo.');
            }
            if ($takes === 'image' && empty($link['image'])) {
                throw new RuntimeException('This link has no preview picture, and a ' . $label . ' pin needs one. Take ' . $label . ' off this post, or post a photo (the pin can link to the address).');
            }
        } elseif ($files === []) {
            // a words-only post (2026-12-14)
            if (empty($info['text'])) {
                $needs = empty($info['image']) ? ['a video', 'a video'] : ['a photo or a video', 'a photo'];

                throw new RuntimeException($label . ' needs ' . $needs[0] . ': it does not take a post with words only. Add ' . $needs[1] . ', or take ' . $label . ' off this post.');
            }
            if (trim($caption) === '') {
                throw new RuntimeException('This post has no photo, no video and no words. Write the words (or add a photo) and retry.');
            }
        } elseif (count($files) > 1) {
            $most = (int) ($info['images'] ?? 1);
            // 2026-12-24: photos and videos together only where the platform takes them together (config mixed)
            $video = (bool) array_filter($files, fn (StudioMedia $m) => $m->kind !== 'image');
            if ($video && empty($info['mixed'])) {
                throw new RuntimeException($label . ' takes photos or one video in a post, not both together. Edit the post and pick what goes to ' . $label . ' in step 4 (Finish for each), then retry.');
            }
            if ($most < 2) {
                throw new RuntimeException($label . ' takes one photo per post; this one has ' . count($files) . '. Give ' . $label . ' its own photo, or take it off this post.');
            }
            if (count($files) > $most) {
                throw new RuntimeException($label . ' takes at most ' . $most . ($video ? ' photos and videos' : ' photos') . ' in one post; this one has ' . count($files) . '. Take some off (or give ' . $label . ' its own set) and retry.');
            }
        }

        $max = (int) ($info['captionMax'] ?? 0);
        $length = mb_strlen($caption);
        if ($max > 0 && $length > $max) {
            throw new RuntimeException('The caption is ' . $length . ' characters; ' . $label . ' takes at most ' . $max . '. Shorten it (or give ' . $label . ' its own caption) and retry.');
        }

        $maxSeconds = (int) ($info['maxSeconds'] ?? 0);
        // a video among other files: the platform's own limit for that (Instagram carousels: 60 s)
        if (count($files) > 1 && ! empty($info['mixVideoSeconds'])) {
            $maxSeconds = $maxSeconds > 0 ? min($maxSeconds, (int) $info['mixVideoSeconds']) : (int) $info['mixVideoSeconds'];
        }
        foreach ($files as $m) {
            if ($m->kind === 'video' && $maxSeconds > 0 && $m->durationMs && $m->durationMs > $maxSeconds * 1000 + 500) {
                throw new RuntimeException('The video is ' . round($m->durationMs / 1000) . ' s long; ' . $label . ' takes at most ' . $maxSeconds . ' s'
                    . (count($files) > 1 && ! empty($info['mixVideoSeconds']) ? ' in a post with several files' : '') . '. Trim it in the editor and retry.');
            }
        }

        return $files;
    }

    /** Saves what the platform said: published (with its link), or processing until nextCheckAt. */
    private static function store(StudioPostTarget $t, PublishResult $result, bool $countAttempt): void
    {
        $now = self::now();
        $attempts = (int) $t->attempts + ($countAttempt ? 1 : 0);

        if ($result->isDone()) {
            $t->forceFill([
                'status' => 'published',
                'externalId' => self::cut($result->externalId, 190),
                'externalUrl' => self::cut($result->url, 500),
                'publishedAt' => $now,
                'processing' => null,
                'nextCheckAt' => null,
                'lastError' => null,
                'attempts' => $attempts,
            ])->save();

            return;
        }

        $state = $countAttempt ? $result->state : array_merge((array) $t->processing, $result->state);
        $state['since'] = $countAttempt ? $now->format('Y-m-d H:i:s') : ($state['since'] ?? $now->format('Y-m-d H:i:s'));
        $t->forceFill([
            'status' => 'processing',
            'processing' => $state,
            'nextCheckAt' => $now->copy()->addSeconds($result->checkInSeconds),
            'lastError' => null,
            'attempts' => $attempts,
        ])->save();
    }

    private static function publishFailed(StudioPostTarget $t, Throwable $e, ?StudioAccount $account): void
    {
        $now = self::now();
        $attempts = (int) $t->attempts + 1;
        $label = self::label($t->platform);
        $message = self::message($e, $label);
        // a retry that must look first (retry()) still must after a try that never reached the extension
        $keep = empty(((array) $t->processing)['lookFirst']) ? null : ['lookFirst' => true];

        if (self::transient($e) && $attempts < self::MAX_ATTEMPTS) {
            $at = $now->copy()->addMinutes(5 * $attempts);
            $t->forceFill([
                'status' => 'scheduled',
                'scheduledAt' => $at,
                'attempts' => $attempts,
                'processing' => $keep,
                'nextCheckAt' => null,
                'lastError' => self::cut($message . ' Trying again at ' . $at->format('g:i A') . '.'),
            ])->save();

            return;
        }

        $t->forceFill([
            'status' => 'failed',
            'attempts' => $attempts,
            'processing' => $keep,
            'nextCheckAt' => null,
            'lastError' => self::cut($message),
        ])->save();
        if ($account) {
            self::accountFailed($account, $e, $message);
        }
        self::logUnexpected($e, $t);
    }

    private static function accountWorked(StudioAccount $account): void
    {
        $account->forceFill(['lastUsedAt' => self::now(), 'lastError' => null, 'status' => 'connected'])->save();
    }

    private static function accountFailed(StudioAccount $account, Throwable $e, string $message): void
    {
        $fields = ['lastError' => self::cut($message)];
        if ($e->getCode() === StudioPlatform::SIGNED_OUT) {
            $fields['status'] = 'expired';
        }
        $account->forceFill($fields)->save();
    }

    private static function transient(Throwable $e): bool
    {
        return $e instanceof ConnectionException || ($e instanceof RuntimeException && $e->getCode() === StudioPlatform::RETRY);
    }

    private static function message(Throwable $e, string $label): string
    {
        if ($e instanceof ConnectionException) {
            return 'Could not reach ' . $label . ' (' . self::cut($e->getMessage(), 200) . ').';
        }
        // Only the platforms' own (plain RuntimeException) messages are shown: a
        // database or bucket error is a RuntimeException too, but carries SQL and hosts.
        if (! StudioErrors::isOwn($e)) {
            return 'Something went wrong on this server while posting to ' . $label . ' (the details are in the server log).';
        }

        return $e->getMessage();
    }

    private static function logUnexpected(Throwable $e, StudioPostTarget $t): void
    {
        if (! StudioErrors::isOwn($e) && ! $e instanceof ConnectionException) {
            Log::error('Studio publish failed unexpectedly', ['targetId' => $t->id, 'platform' => $t->platform, 'error' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
        }
    }

    /** The post's status from its targets'. */
    private static function rollUp(StudioPostTarget $t): void
    {
        $post = StudioPost::find($t->postId);
        if ($post) {
            $post->refreshStatus();
        }
    }

    /** When the target started processing (the deadline counts from there). */
    private static function since(StudioPostTarget $t): Carbon
    {
        $since = ((array) $t->processing)['since'] ?? null;
        try {
            return $since ? Carbon::parse($since, 'Asia/Manila') : ($t->updated_at ?: self::now());
        } catch (Throwable $e) {
            return self::now();
        }
    }

    private static function label(string $platform): string
    {
        return (string) config('studio.platforms.' . $platform . '.label', ucfirst($platform));
    }

    private static function cut(?string $text, int $length = 480): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }

        return mb_substr($text, 0, $length);
    }

    private static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }
}
