<?php

namespace App\Services\Studio;

use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioShareSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Company Facebook Page posts shared to the admin's own Facebook profile.
 *
 * Facebook's API cannot post to a personal profile, so the "DS AXIS Facebook
 * Sharer" Chrome extension does it in the admin's own signed-in Facebook tab:
 * it opens the Page post, presses Share, types the words and presses Post,
 * like a person would. DS AXIS plans everything:
 *
 *   plan()          a Page post that went live gets a share, due a random
 *                   20-90 minutes later (inside the sharing hours)
 *   writeCaptions() the AI writes the words in the admin's voice; with
 *                   "review first" they wait for the admin's OK. 2026-12-24:
 *                   the composer may give the words instead (ownWords: the
 *                   admin's own, or the post's caption), or a note for the AI
 *   next()          the extension asks for work: the next share that is due,
 *                   one at a time, at most dailyMax a day
 *   report()        how it went. A share is never tried again once Post may
 *                   have been pressed: only failures before that (signed out,
 *                   the page or its Share button did not show) are retried.
 */
class StudioProfileShares
{
    /** A share the extension started but never reported on is "unsure" after this. */
    public const SHARING_MINUTES = 15;

    /** Tries for a share that failed before anything was pressed. */
    public const MAX_ATTEMPTS = 3;

    public const AI_ATTEMPTS = 3;

    /** Page posts older than this when they are noticed are not shared. */
    public const LOOKBACK_HOURS = 48;

    /** Failures where nothing was posted: worth another try later. */
    public const SAFE_RETRY = ['logged_out', 'no_tab', 'page_not_loaded', 'post_missing', 'no_share_button', 'no_composer', 'timeout_before_post', 'extension_error'];

    /**
     * The extension version that finds a reel's Share button (2026-12-10): a reel's page says
     * only "Share, 0 shares" (no Page name) and draws the next reels below it. Older ones
     * fail there ("Share button was not found"), so a reel's shares wait for it.
     */
    public const REEL_AGENT = '1.5.1';

    /** A Page post that is a reel or a video: its address is the reel's (or video's) own page. */
    public static function isReelUrl(?string $url): bool
    {
        return (bool) preg_match('~facebook\.com/(?:reels?/\d|watch/?\?|[^/?#]+/videos/)~i', (string) $url);
    }

    /** True when the extension in Chrome is too old to share this Page post (a reel). */
    public static function agentTooOldFor(StudioShareSetting $s, ?string $url): bool
    {
        return self::isReelUrl($url) && version_compare((string) ($s->agentVersion ?: '0'), self::REEL_AGENT, '<');
    }

    public static function reelUpdateMessage(): string
    {
        return 'Download the extension again (Studio > Settings) and reload it in Chrome: version ' . self::REEL_AGENT . ' is needed to share a reel.';
    }

    public static function installed(): bool
    {
        try {
            return Schema::hasTable('studio_profile_shares');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /** Every minute (studio:run): plans new shares and writes their words. */
    public static function run(): array
    {
        if (! self::installed()) {
            return ['planned' => 0, 'written' => 0];
        }

        return ['planned' => self::plan(), 'written' => self::writeCaptions(5)];
    }

    /** New shares for Facebook Page posts that went live since the extension was set up. */
    public static function plan(): int
    {
        $made = 0;
        foreach (StudioShareSetting::active()->where('enabled', true)->whereNotNull('agentTokenHash')->get() as $s) {
            $since = self::now()->subHours(self::LOOKBACK_HOURS);
            if ($s->activeSince && $s->activeSince->gt($since)) {
                $since = $s->activeSince->copy();
            }
            $taken = StudioProfileShare::query()->select('targetId');
            // (a wider look than the 20 made per run: posts the admin said no to are skipped below, never stored)
            $targets = StudioPostTarget::active()->forUser($s->usersId)->with('post')
                ->where('platform', 'facebook')->where('status', 'published')
                ->whereNotNull('externalUrl')->where('publishedAt', '>=', $since)
                ->whereNotIn('id', $taken)->orderBy('publishedAt')->limit(200)->get();
            $planned = 0;
            foreach ($targets as $t) {
                $post = $t->post;
                if (! $post || $post->delete_status !== 'active') {
                    continue;
                }
                // 2026-12-14: the composer's "Share it to your Facebook profile" for THIS post wins;
                // no choice (older posts, the library) = the companies picked in Settings, as before
                $choice = self::choice($t);
                if ($choice === false || ($choice === null && ! $s->sharesBrand($post->brandId))) {
                    continue;
                }
                if ($planned >= 20) {
                    break;
                }
                $planned++;
                // 2026-12-24: the words the composer gave (theirs, or the post's caption) go as they are
                $own = self::ownWords($t);
                StudioProfileShare::create([
                    'usersId' => $s->usersId,
                    'postId' => $post->id,
                    'targetId' => $t->id,
                    'brandId' => $post->brandId,
                    'postUrl' => mb_substr((string) $t->externalUrl, 0, 500),
                    'caption' => $own,
                    'status' => $own !== null ? 'ready' : 'writing',
                    'dueAt' => self::dueAt($s, $t->publishedAt ?: self::now()),
                    'delete_status' => 'active',
                ]);
                $made++;
            }
        }

        return $made;
    }

    /**
     * The composer's choice for this Facebook Page post (2026-12-14, target option
     * shareProfile): true = share it to the profile, false = do not, null = not
     * chosen (Settings decide: the companies ticked there). Sharing itself must
     * still be switched on and the extension set up; the delay, the hours and the
     * day's limit apply either way.
     */
    public static function choice(StudioPostTarget $t): ?bool
    {
        $v = data_get((array) $t->options, 'shareProfile');

        return $v === null ? null : filter_var($v, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The words the composer gave for the share to the profile (2026-12-24, target options profileWords /
     * profileCaption): the admin's own, or the post's caption (this Facebook target's, else the post's).
     * Null = the AI writes them (with profileNote, when given).
     */
    public static function ownWords(StudioPostTarget $t): ?string
    {
        $o = (array) $t->options;
        $mode = (string) ($o['profileWords'] ?? 'ai');
        $text = match ($mode) {
            'mine' => (string) ($o['profileCaption'] ?? ''),
            'post' => (string) ($t->caption ?: ($t->post ? $t->post->caption : '')),
            default => '',
        };
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));

        return $text === '' ? null : mb_substr($text, 0, 2000);
    }

    /** The admin's note for the AI that writes the share's words (target option profileNote), or null. */
    public static function aiNote(?StudioPostTarget $t): ?string
    {
        $note = $t ? trim((string) data_get((array) $t->options, 'profileNote', '')) : '';

        return $note === '' ? null : mb_substr($note, 0, 500);
    }

    /** A random 20-90 minutes (the admin's range) after $from, moved into the sharing hours. */
    public static function dueAt(StudioShareSetting $s, Carbon $from): Carbon
    {
        $min = max(0, (int) $s->delayMin);
        $max = max($min, (int) $s->delayMax);
        $at = $from->copy()->timezone('Asia/Manila')->addSeconds(random_int($min * 60, $max * 60));

        return self::intoWindow($s, $at);
    }

    /** $at if it is inside the sharing hours; else a random few minutes after the next start. */
    public static function intoWindow(StudioShareSetting $s, Carbon $at): Carbon
    {
        [$start, $end] = $s->window($at);
        if ($at->gte($start) && $at->lt($end)) {
            return $at;
        }
        $next = $at->lt($start) ? $start : $s->window($at->copy()->addDay())[0];

        return $next->copy()->addSeconds(random_int(2 * 60, 40 * 60));
    }

    /** The AI writes the words of shares still "writing". */
    public static function writeCaptions(int $limit = 5): int
    {
        $written = 0;
        $rows = StudioProfileShare::active()->where('status', 'writing')->orderBy('dueAt')->limit($limit)->get();
        foreach ($rows as $share) {
            $s = StudioShareSetting::active()->forUser($share->usersId)->first();
            if (! $s) {
                continue;
            }
            if (self::write($share, $s)) {
                $written++;
            }
        }

        return $written;
    }

    /** True when the words were written. A failure is kept on the share; after three it waits for the admin. */
    public static function write(StudioProfileShare $share, StudioShareSetting $s): bool
    {
        $post = $share->post;
        if (! $post) {
            $share->update(['status' => 'skipped', 'lastError' => 'The Studio post is gone.']);

            return false;
        }
        if (! StudioText::available()) {
            $share->update(['status' => 'review', 'lastError' => 'No AI key is set up (Studio > Settings > AI), so the words were not written. Write them here, then approve.']);

            return false;
        }
        $earlier = StudioProfileShare::active()->forUser($share->usersId)->where('id', '!=', $share->id)->whereNotNull('caption')
            ->orderByDesc('id')->limit(5)->pluck('caption')->all();
        try {
            $text = StudioText::profileShare($post, $post->brand, $s->voice, $earlier, self::aiNote($share->target));
        } catch (\Throwable $e) {
            $tries = (int) $share->aiAttempts + 1;
            $share->update([
                'aiAttempts' => $tries,
                'status' => $tries >= self::AI_ATTEMPTS ? 'review' : 'writing',
                'lastError' => mb_substr('The AI could not write the words: ' . $e->getMessage() . ($tries >= self::AI_ATTEMPTS ? ' Write them here, then approve.' : ''), 0, 500),
            ]);

            return false;
        }
        $share->update([
            'caption' => $text,
            'aiAttempts' => (int) $share->aiAttempts + 1,
            'status' => $s->reviewFirst ? 'review' : 'ready',
            'lastError' => null,
        ]);

        return true;
    }

    /** Shares today (Asia/Manila) that were shared, or may have been. */
    public static function sharedToday(int $userId): int
    {
        $today = self::now()->startOfDay();

        return StudioProfileShare::active()->forUser($userId)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereIn('status', ['shared', 'unsure'])->where('sharedAt', '>=', $today))
                ->orWhere(fn ($q) => $q->whereIn('status', ['sharing', 'unsure'])->where('startedAt', '>=', $today)))
            ->count();
    }

    /**
     * The extension's next step: {task, wait, message}. Since 2026-12-04 the
     * extension also works for Facebook Groups, so the whole queue (this test
     * and profile shares first, then the group checks, shares and reads) is
     * StudioGroupShares::next(); one step at a time across all of them.
     */
    public static function next(StudioShareSetting $s): array
    {
        return StudioGroupShares::next($s);
    }

    /**
     * Who posted the Page post (the Facebook Page's name, the company's name), so the extension
     * presses that post's Share button and never another one on the page (Facebook's buttons
     * say "Share Anee.io's post, 2 shares").
     */
    public static function owners(?StudioPostTarget $target, $brand = null): array
    {
        $names = [];
        if ($target && $target->account) {
            $names[] = (string) $target->account->name;
        }
        if ($brand) {
            $names[] = (string) $brand->name;
        }
        $names = array_map(fn ($n) => mb_substr(trim($n), 0, 120), $names);

        return array_values(array_unique(array_filter($names, fn ($n) => $n !== '')));
    }

    /** A share whose run never reported back: it may have gone out, so it is not tried again. */
    public static function expireStale(StudioShareSetting $s, ?Carbon $now = null): void
    {
        $now = $now ?: self::now();
        StudioProfileShare::active()->forUser($s->usersId)->where('status', 'sharing')
            ->where('startedAt', '<', $now->copy()->subMinutes(self::SHARING_MINUTES))
            ->update(['status' => 'unsure', 'lastError' => 'The extension started sharing this but never said how it went. Look at your Facebook profile: mark it shared, or share it again.']);
    }

    /** "Try it without posting", when the admin asked for it: {task, wait, message} or null. */
    public static function testTask(StudioShareSetting $s, ?Carbon $now = null): ?array
    {
        $now = $now ?: self::now();
        if (! ($s->testRequestedAt && ! $s->testStartedAt && $s->testUrl)) {
            return null;
        }
        $s->forceFill(['testStartedAt' => $now])->save();
        $sample = StudioProfileShare::active()->forUser($s->usersId)->whereNotNull('caption')->orderByDesc('id')->value('caption');
        $target = StudioPostTarget::active()->forUser($s->usersId)->with('post.brand', 'account')->where('externalUrl', $s->testUrl)->first();

        return [
            'task' => ['id' => 'test', 'type' => 'share', 'dryRun' => true, 'url' => $s->testUrl,
                'text' => $sample ?: 'This is only a test from DS AXIS: it is typed in but never posted.',
                'owner' => self::owners($target, $target && $target->post ? $target->post->brand : null)],
            'wait' => 60,
            'message' => 'Trying the share steps without posting',
        ];
    }

    /** A profile share is being shared right now. */
    public static function sharing(int $userId): bool
    {
        return StudioProfileShare::active()->forUser($userId)->where('status', 'sharing')->exists();
    }

    /**
     * The profile share that is due, as {task, wait, message} (task null when
     * none may go now: switched off, not due yet, outside the hours, or the
     * day's limit reached; those move its time like before).
     */
    public static function dueTask(StudioShareSetting $s, ?Carbon $now = null): array
    {
        $now = $now ?: self::now();
        if (! $s->enabled) {
            return ['task' => null, 'wait' => 300, 'message' => 'Sharing is switched off in DS AXIS.'];
        }
        $due = StudioProfileShare::active()->forUser($s->usersId)->where('status', 'ready')->orderBy('dueAt');
        // a reel's share waits for an extension that can share reels (the others go meanwhile)
        $ready = (clone $due)->where('dueAt', '<=', $now)->limit(20)->get();
        $share = $ready->first(fn (StudioProfileShare $x) => ! self::agentTooOldFor($s, $x->postUrl));
        if (! $share && $ready->isNotEmpty()) {
            return ['task' => null, 'wait' => 900, 'message' => self::reelUpdateMessage(), 'held' => true];
        }
        if (! $share) {
            $upcoming = (clone $due)->first();
            $wait = $upcoming ? max(60, min(900, $now->diffInSeconds($upcoming->dueAt, false))) : 600;

            return ['task' => null, 'wait' => (int) $wait, 'message' => $upcoming ? 'Next share at ' . $upcoming->dueAt->format('g:i A') . '.' : 'Nothing to share.'];
        }
        if (! $s->inWindow($now)) {
            $share->update(['dueAt' => self::intoWindow($s, $now)]);

            return ['task' => null, 'wait' => 900, 'message' => 'Outside your sharing hours; next share at ' . $share->dueAt->format('M j, g:i A') . '.', 'held' => true];
        }
        if (self::sharedToday($s->usersId) >= max(1, (int) $s->dailyMax)) {
            $share->update(['dueAt' => self::intoWindow($s, $s->window($now->copy()->addDay())[0])]);

            return ['task' => null, 'wait' => 900, 'message' => 'Today\'s ' . $s->dailyMax . ' share(s) are done; the next one is tomorrow.', 'held' => true];
        }

        return self::start($share, $now);
    }

    /**
     * The share the admin pressed "Share now" on, as {task, wait, message}, or null.
     * It goes at this check: not held back by the sharing hours, the day's limit or
     * the gap after a group share (the admin asked for it).
     */
    public static function nowTask(StudioShareSetting $s, ?Carbon $now = null): ?array
    {
        $now = $now ?: self::now();
        $key = StudioGroupShares::key($s, 'now');
        $id = (int) Cache::get($key, 0);
        if (! $id) {
            return null;
        }
        Cache::forget($key);
        $share = StudioProfileShare::active()->forUser($s->usersId)->where('status', 'ready')->find($id);

        // (a reel with an extension too old for it: dueTask() says to download it again)
        return $share && trim((string) $share->caption) !== '' && ! self::agentTooOldFor($s, $share->postUrl) ? self::start($share, $now) : null;
    }

    private static function start(StudioProfileShare $share, Carbon $now): array
    {
        $share->update(['status' => 'sharing', 'startedAt' => $now, 'attempts' => (int) $share->attempts + 1]);
        $brand = $share->brand;

        return [
            'task' => ['id' => $share->id, 'type' => 'share', 'dryRun' => false, 'url' => $share->postUrl, 'text' => (string) $share->caption,
                'owner' => self::owners($share->target, $brand)],
            'wait' => 60,
            'message' => 'Sharing ' . ($brand ? $brand->name . '\'s' : 'a') . ' Page post to your profile',
        ];
    }

    /**
     * How a step went: {taskId, ok, error: {code, message}, result: {...}}.
     * Returns the message to show (null when the step is unknown).
     */
    public static function report(StudioShareSetting $s, $taskId, bool $ok, array $error, array $result): ?string
    {
        $now = self::now();
        $code = mb_substr((string) ($error['code'] ?? ''), 0, 40);
        $said = trim(mb_substr((string) ($error['message'] ?? ''), 0, 400));

        if (in_array($code, ['logged_out', 'challenge'], true)) {
            $s->forceFill(['agentState' => $code, 'agentMessage' => mb_substr($said, 0, 255)])->save();
        } elseif ($ok) {
            $s->forceFill(['agentState' => 'ok', 'agentMessage' => null])->save();
        }

        if ($taskId === 'test') {
            $s->forceFill(['testRequestedAt' => null, 'testStartedAt' => null, 'testResult' => [
                'ok' => $ok, 'at' => $now->format('Y-m-d H:i:s'), 'code' => $code ?: null, 'message' => $ok ? null : ($said ?: 'Failed.'),
                'steps' => array_slice(array_map(fn ($x) => mb_substr((string) $x, 0, 160), (array) ($result['steps'] ?? [])), 0, 12),
            ]])->save();

            return $ok ? 'The test went through every step without posting.' : 'The test stopped: ' . $said;
        }

        $share = StudioProfileShare::active()->forUser($s->usersId)->find((int) $taskId);
        if (! $share) {
            return null;
        }
        if ($ok) {
            $fill = ['status' => 'shared', 'sharedAt' => $now, 'lastError' => null];
            // 2026-12-04: the extension may say where the post landed; its numbers are read later
            // (2026-12-31: without its link too, looked for on the profile by its words: StudioGroupShares::metricsTask)
            $permalink = StudioGroupShares::permalink($result['permalink'] ?? null);
            if (StudioGroupShares::installed()) {
                $days = StudioGroupShares::cfg($s)['metricsDays'];
                if ($permalink !== null) {
                    $fill['permalink'] = $permalink;
                }
                $fill['nextMetricsAt'] = $days && ($permalink !== null || StudioGroupShares::findable($share->caption)) ? $now->copy()->addDays($days[0]) : null;
            }
            $share->update($fill);

            return 'Shared to your profile.';
        }
        $message = $said !== '' ? $said : 'The extension could not share it.';
        if ($code === 'needs_you') {
            $share->update(['status' => 'failed', 'lastError' => mb_substr($message, 0, 500)]);
        } elseif (in_array($code, self::SAFE_RETRY, true) && (int) $share->attempts < self::MAX_ATTEMPTS) {
            // nothing was posted: again later, inside the hours
            $share->update(['status' => 'ready', 'dueAt' => self::intoWindow($s, $now->copy()->addMinutes(random_int(30, 60))),
                'lastError' => mb_substr($message . ' Trying again later.', 0, 500)]);
        } elseif (in_array($code, ['unsure', 'post_pressed'], true)) {
            $share->update(['status' => 'unsure', 'lastError' => mb_substr($message, 0, 500)]);
        } else {
            $share->update(['status' => 'failed', 'lastError' => mb_substr($message, 0, 500)]);
        }

        return $message;
    }

    /** The admin's buttons: approve | skip | retry | now | done | rewrite, with new words for approve. */
    public static function act(StudioProfileShare $share, StudioShareSetting $s, string $action, ?string $caption = null): string
    {
        $now = self::now();
        switch ($action) {
            case 'approve':
            case 'now':
                $text = trim((string) ($caption ?? $share->caption));
                if ($text === '') {
                    throw new \RuntimeException('Write the words to share first.');
                }
                if (mb_strlen($text) > 2000) {
                    throw new \RuntimeException('Keep the words under 2,000 characters.');
                }
                if (! in_array($share->status, ['review', 'ready', 'failed', 'unsure', 'skipped'], true)) {
                    throw new \RuntimeException('This share is ' . mb_strtolower($share->statusLabel()) . '; it cannot be changed now.');
                }
                $due = $action === 'now' ? $now : ($share->dueAt && $share->dueAt->gt($now) ? $share->dueAt : $now);
                $share->update(['caption' => $text, 'status' => 'ready', 'dueAt' => $action === 'now' ? $due : self::intoWindow($s, $due), 'lastError' => null,
                    'attempts' => in_array($share->status, ['failed', 'unsure'], true) ? 0 : $share->attempts]);
                if ($action !== 'now') {
                    return 'Approved. It shares around ' . $share->dueAt->format('M j, g:i A') . '.';
                }
                // 2026-12-08: "Share now" means now: the next check hands this one out first (nowTask)
                Cache::put(StudioGroupShares::key($s, 'now'), $share->id, $now->copy()->addHours(6));
                if (! $s->enabled) {
                    return 'Saved. Sharing to your profile is switched off (Studio > Settings), so it goes once you turn it on.';
                }

                return $s->agentOnline()
                    ? 'Shares at the extension\'s next check (within a minute).'
                    : 'Shares at the extension\'s next check. It has not checked in for a while: open Chrome (signed in to Facebook).';
            case 'skip':
                if ($share->status === 'sharing') {
                    throw new \RuntimeException('It is being shared right now.');
                }
                $share->update(['status' => 'skipped']);

                return 'Skipped. It will not be shared.';
            case 'done':
                $share->update(['status' => 'shared', 'sharedAt' => $share->sharedAt ?: $now, 'lastError' => null]);

                return 'Marked as shared.';
            case 'rewrite':
                if (in_array($share->status, ['sharing', 'shared'], true)) {
                    throw new \RuntimeException('It has already been shared.');
                }
                $share->update(['status' => 'writing', 'aiAttempts' => 0]);
                self::write($share->fresh(), $s);
                $share->refresh();
                if ($share->status === 'writing' || ($share->lastError && ! $share->caption)) {
                    throw new \RuntimeException($share->lastError ?: 'The AI could not write it. Try again.');
                }

                return 'New words written.';
        }

        throw new \RuntimeException('Unknown action.');
    }
}
