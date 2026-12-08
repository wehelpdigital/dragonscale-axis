<?php

namespace App\Http\Controllers\Linkedin;

use App\Models\LinkedinAgentTask;
use App\Models\LinkedinCampaign;
use App\Models\LinkedinContact;
use App\Models\LinkedinEngageReply;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Models\LinkedinTemplate;
use App\Services\Linkedin\LinkedinAi;
use App\Services\Linkedin\LinkedinDailyPlan;
use App\Services\Linkedin\LinkedinEngage;
use App\Services\Linkedin\LinkedinEngageReplies;
use App\Services\Linkedin\LinkedinPlanner;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * LinkedIn > Engage: comments on target customers' posts. The extension reads
 * campaign prospects' recent posts at random, and when they have nothing, the
 * admin's own connections' (LinkedinContact); the AI writes a comment specific
 * to the post and the person; they go out at random times through the day (LinkedinDailyPlan).
 * Replies people write under those comments are found, liked and answered
 * (LinkedinEngageReplies; the "Replies to you" tab).
 * Settings for it are saved through LinkedinSettingsController (section engage).
 */
class LinkedinEngageController extends LinkedinController
{
    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Engage');
        }
        $settings = $this->settings();

        return view('linkedin.engage', [
            'settings' => $settings,
            'plan' => LinkedinDailyPlan::summary($settings),
            'usage' => LinkedinPlanner::usage($settings),
            'campaigns' => LinkedinCampaign::active()->forUser($this->userId())->orderByDesc('id')->get(['id', 'name', 'status', 'engageMode']),
            'engageModes' => LinkedinCampaign::ENGAGE_MODES,
            'hasAi' => $settings->hasAi(),
            'commentTemplates' => LinkedinTemplate::active()->forUser($this->userId())->kind('post_comment')->count(),
            'contactsKnown' => LinkedinContact::active()->forUser($this->userId())->count(),
            'readsContacts' => LinkedinPlanner::extensionReadsContacts($settings),
            'readsFeed' => version_compare((string) ($settings->agentVersion ?: '0'), LinkedinPlanner::FEED_VERSION, '>='),
            'feedVersion' => LinkedinPlanner::FEED_VERSION,
            // comments LinkedIn refused from an extension older than 1.5.0 (the page asks to update it)
            'refusedComments' => LinkedinEngagement::active()->forUser($this->userId())->whereIn('status', ['skipped', 'failed'])
                ->where('lastError', 'like', '%would not take a comment%')->count(),
            'extensionVersion' => \App\Services\Linkedin\LinkedinExtension::version(),
            'repliesSupported' => LinkedinEngageReplies::supported($settings),
            'repliesVersion' => LinkedinEngageReplies::VERSION,
        ]);
    }

    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The LinkedIn tables are not installed yet.', 503);
        }
        $tab = (string) $request->query('tab', 'review');
        $replyCounts = LinkedinEngageReply::active()->forUser($this->userId())->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        if ($tab === 'replies') {
            return $this->json([
                'replies' => $this->replies(),
                'round' => $this->round($this->settings()),
                'counts' => $this->counts($replyCounts),
            ]);
        }
        $query = LinkedinEngagement::active()->forUser($this->userId());
        match ($tab) {
            'queued' => $query->where('status', 'queued'),
            'commented' => $query->where('status', 'commented'),
            'other' => $query->whereIn('status', ['skipped', 'failed']),
            default => $query->where('status', 'held'),
        };
        $rows = $query->orderByDesc($tab === 'commented' ? 'commentedAt' : 'id')->limit(100)->get();
        $campaigns = LinkedinCampaign::forUser($this->userId())->pluck('name', 'id');
        $counts = LinkedinEngagement::active()->forUser($this->userId())->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        return $this->json([
            'engagements' => $rows->map(fn (LinkedinEngagement $e) => [
                'id' => $e->id,
                'status' => $e->status,
                'statusLabel' => LinkedinEngagement::STATUSES[$e->status] ?? $e->status,
                'statusBadge' => LinkedinEngagement::STATUS_BADGES[$e->status] ?? 'bg-secondary',
                'statusNote' => $e->statusNote,
                'authorName' => $e->authorName ?: 'LinkedIn member',
                'authorHeadline' => $e->authorHeadline,
                'campaign' => $campaigns[$e->campaignId] ?? null,
                'contact' => $e->contactId !== null,
                'postText' => $e->postText,
                'postUrl' => $e->postUrl,
                'posted' => $e->postedAt ? $e->postedAt->format('M j, g:i A') : null,
                'commentText' => $e->commentText,
                'commented' => $e->commentedAt ? $e->commentedAt->format('M j, g:i A') : null,
                'likeIt' => (bool) $e->likeIt,
                'liked' => (bool) $e->liked,
                'lastError' => $e->lastError,
                'editable' => in_array($e->status, ['held', 'queued', 'failed', 'skipped'], true),
                // replies under the comment (LinkedinEngageReplies)
                'replyCount' => (int) $e->replyCount,
                'repliesChecked' => $e->repliesCheckedAt ? $e->repliesCheckedAt->format('M j, g:i A') : null,
                'repliesNext' => $e->repliesCheckAt ? $e->repliesCheckAt->format('M j, g:i A') : null,
            ])->values(),
            'round' => $this->round($this->settings()),
            'counts' => $this->counts($replyCounts, $counts),
        ]);
    }

    /** The tabs' numbers. "replies" are the answers still to go out; "repliesHeld" the ones waiting for the admin. */
    private function counts($replyCounts, $counts = null): array
    {
        $counts ??= LinkedinEngagement::active()->forUser($this->userId())->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        return [
            'review' => (int) ($counts['held'] ?? 0),
            'queued' => (int) ($counts['queued'] ?? 0),
            'commented' => (int) ($counts['commented'] ?? 0),
            'other' => (int) (($counts['skipped'] ?? 0) + ($counts['failed'] ?? 0)),
            'replies' => (int) (($replyCounts['held'] ?? 0) + ($replyCounts['queued'] ?? 0)),
            'repliesHeld' => (int) ($replyCounts['held'] ?? 0),
        ];
    }

    /** The replies under the admin's comments, those needing the admin first, then the newest. */
    private function replies(): array
    {
        $rows = LinkedinEngageReply::active()->forUser($this->userId())
            ->orderByRaw("CASE status WHEN 'held' THEN 0 WHEN 'queued' THEN 1 WHEN 'failed' THEN 2 ELSE 3 END")->orderByDesc('id')->limit(100)->get();
        $engagements = LinkedinEngagement::whereIn('id', $rows->pluck('engagementId')->unique()->values())->get()->keyBy('id');

        return $rows->map(function (LinkedinEngageReply $r) use ($engagements) {
            $e = $engagements[$r->engagementId] ?? null;

            return [
                'id' => $r->id,
                'status' => $r->status,
                'statusLabel' => $r->likeOnly && $r->status === 'replied' ? 'Liked' : (LinkedinEngageReply::STATUSES[$r->status] ?? $r->status),
                'statusBadge' => LinkedinEngageReply::STATUS_BADGES[$r->status] ?? 'bg-secondary',
                'statusNote' => $r->statusNote,
                'authorName' => $r->authorName ?: 'LinkedIn member',
                'authorHeadline' => $r->authorHeadline,
                'body' => $r->body,
                'written' => $r->repliedAt ? $r->repliedAt->format('M j, g:i A') : null,
                'found' => $r->created_at ? $r->created_at->format('M j, g:i A') : null,
                'replyText' => $r->replyText,
                'likeOnly' => (bool) $r->likeOnly,
                'likeIt' => (bool) $r->likeIt,
                'liked' => (bool) $r->liked,
                'answered' => $r->answeredAt ? $r->answeredAt->format('M j, g:i A') : null,
                'due' => $r->dueAt && $r->dueAt->gt(LinkedinSetting::now()) ? $r->dueAt->format('g:i A') : null,
                'lastError' => $r->lastError,
                'editable' => in_array($r->status, ['held', 'queued', 'failed', 'skipped'], true),
                'postAuthor' => $e?->authorName ?: 'someone',
                'myComment' => $e?->commentText,
                'link' => $e ? LinkedinEngageReplies::permalink($e, $r) : null,
            ];
        })->values()->all();
    }

    /**
     * An answer to a reply under one of the admin's comments: approve (with the
     * words as edited) | now (approve and send at the next step) | skip | draft
     * (the AI writes it now; kept when the answer was still blank).
     */
    public function replyAction(Request $request)
    {
        $r = LinkedinEngageReply::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $r) {
            return $this->fail('Not found.', 404);
        }
        $action = (string) $request->input('action');
        $s = $this->settings();
        if (in_array($action, ['approve', 'now', 'skip'], true) && $r->status === 'replied') {
            return $this->fail('This reply was already answered.');
        }

        if ($action === 'approve' || $action === 'now') {
            $text = trim(str_replace("\r\n", "\n", (string) $request->input('replyText', $r->replyText)));
            if ($text === '' && ! $r->likeOnly) {
                return $this->fail('Write the answer first.');
            }
            if (mb_strlen($text) > LinkedinTemplate::MAX_LENGTH['post_comment']) {
                return $this->fail('An answer can be up to 1,250 characters.');
            }
            if ($action === 'now' && ! $s->agentTokenHash) {
                return $this->fail('Connect the Chrome extension first (Settings > Chrome extension): it is what answers on LinkedIn.');
            }
            if ($action === 'now' && ! LinkedinEngageReplies::supported($s)) {
                return $this->fail('Your Chrome extension is ' . ($s->agentVersion ? 'version ' . $s->agentVersion : 'an older version') . ': answering replies needs version '
                    . LinkedinEngageReplies::VERSION . '. Download it again in Settings, copy it over the old folder, and press reload on it in chrome://extensions.');
            }
            $r->update([
                'status' => 'queued', 'replyText' => $text !== '' ? $text : null, 'likeOnly' => $text === '',
                'likeIt' => $request->has('like') ? $request->boolean('like') : $r->likeIt,
                'attempts' => 0, 'lastError' => null, 'lockedUntil' => null,
                'statusNote' => $action === 'now' ? 'Answering now, as you asked' : 'Approved by you',
            ]);
            if ($action === 'approve') {
                $hint = ! LinkedinEngageReplies::on($s)
                    ? ($s->engageEnabled && $s->engageReplies !== false ? ' It goes out once the Chrome extension is updated to version ' . LinkedinEngageReplies::VERSION . '.' : ' Engage (or answering replies) is switched off, so it waits until you switch it on.')
                    : ' It goes out at the extension\'s next steps, inside your active hours.';

                return $this->json(null, 'Answer queued.' . $hint);
            }
            Cache::put(LinkedinPlanner::engageReplyNowKey($this->userId()), $r->id, now()->addMinutes(30));
            $paused = $s->pausedUntil && $s->pausedUntil->gt(LinkedinSetting::now());

            return $this->json(['online' => $s->agentOnline()], $paused
                ? 'Asked, but LinkedIn steps are paused until ' . $s->pausedUntil->format('M j, g:i A') . '. Resume in Settings and it goes out right after.'
                : ($s->agentOnline()
                    ? 'Answering at the extension\'s next step, within about a minute. It moves to "Answered" when done; this list refreshes by itself.'
                    : 'Asked, but the extension has not checked in recently. It answers as soon as Chrome is open with the extension on.'));
        }
        if ($action === 'skip') {
            $r->update(['status' => 'skipped', 'statusNote' => 'Skipped by you', 'lockedUntil' => null]);

            return $this->json(null, 'Skipped.');
        }
        if ($action === 'draft') {
            $e = LinkedinEngagement::find($r->engagementId);
            if (! $e) {
                return $this->fail('The comment this reply is under is no longer known.');
            }
            try {
                $text = (new LinkedinAi($s))->answerReply($r, $e, $s->engageInstructions);
            } catch (\RuntimeException $ex) {
                return $this->fail($ex->getMessage(), 422);
            }
            if ($text === LinkedinAi::SKIP) {
                return $this->fail('The AI thinks this reply is not one to answer (spam, hostile or sensitive). Skip it or write your own.');
            }
            $saved = false;
            if (in_array($r->status, ['held', 'queued'], true) && trim((string) $r->replyText) === '' && ! $r->likeOnly) {
                $r->update(['replyText' => $text, 'attempts' => 0, 'lastError' => null, 'statusNote' => $r->status === 'held' ? 'Written by the AI: check it, then approve' : $r->statusNote]);
                $saved = true;
            }

            return $this->json(['text' => $text, 'saved' => $saved], 'Answer written; check it, then approve.');
        }

        return $this->fail('Unknown action.');
    }

    /** "Check replies now" on a commented post: the extension looks at its comments at its next step. */
    public function checkReplies(Request $request)
    {
        $e = LinkedinEngagement::active()->forUser($this->userId())->where('status', 'commented')->find((int) $request->input('id'));
        if (! $e) {
            return $this->fail('Only a post you commented on can be checked for replies.', 404);
        }
        $s = $this->settings();
        if (! $s->agentTokenHash) {
            return $this->fail('Connect the Chrome extension first (Settings > Chrome extension): it is what reads LinkedIn.');
        }
        if (! LinkedinEngageReplies::supported($s)) {
            return $this->fail('Your Chrome extension is ' . ($s->agentVersion ? 'version ' . $s->agentVersion : 'an older version') . ': looking for replies needs version '
                . LinkedinEngageReplies::VERSION . '. Download it again in Settings, copy it over the old folder, and press reload on it in chrome://extensions.');
        }
        $e->update(['repliesMissed' => 0, 'lockedUntil' => null]);
        Cache::put(LinkedinPlanner::engageRepliesNowKey($this->userId()), $e->id, now()->addMinutes(30));

        return $this->json(['online' => $s->agentOnline()], $s->agentOnline()
            ? 'Looking for replies under your comment at the extension\'s next step, within about a minute. New ones show in "Replies to you".'
            : 'Asked, but the extension has not checked in recently. It looks as soon as Chrome is open with the extension on.');
    }

    /** approve (with the text as edited) | now (approve and comment at once) | skip | draft (ask the AI now) */
    public function action(Request $request)
    {
        $e = LinkedinEngagement::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $e) {
            return $this->fail('Not found.', 404);
        }
        $action = (string) $request->input('action');

        if ($action === 'approve') {
            if ($e->status === 'commented') {
                return $this->fail('This post was already commented on.');
            }
            $text = trim(str_replace("\r\n", "\n", (string) $request->input('commentText', $e->commentText)));
            if ($text === '') {
                return $this->fail('Write the comment first.');
            }
            if (mb_strlen($text) > LinkedinTemplate::MAX_LENGTH['post_comment']) {
                return $this->fail('A comment can be up to 1,250 characters.');
            }
            $e->update(['status' => 'queued', 'commentText' => $text, 'likeIt' => $request->has('like') ? $request->boolean('like') : $e->likeIt,
                'attempts' => 0, 'lastError' => null, 'statusNote' => 'Approved by you']);
            $hint = $this->settings()->engageEnabled ? ' It goes out at one of today\'s planned times.' : ' Engage is switched off, so it waits until you switch it on.';

            return $this->json(null, 'Comment queued.' . $hint);
        }
        if ($action === 'now') {
            // "Comment now": approved (with the text as edited) and sent at the extension's next step, whatever the hours and plan.
            if ($e->status === 'commented') {
                return $this->fail('This post was already commented on.');
            }
            $text = trim(str_replace("\r\n", "\n", (string) $request->input('commentText', $e->commentText)));
            if ($text === '') {
                return $this->fail('Write the comment first.');
            }
            if (mb_strlen($text) > LinkedinTemplate::MAX_LENGTH['post_comment']) {
                return $this->fail('A comment can be up to 1,250 characters.');
            }
            $s = $this->settings();
            if (! $s->agentTokenHash) {
                return $this->fail('Connect the Chrome extension first (Settings > Chrome extension): it is what posts the comment.');
            }
            $e->update(['status' => 'queued', 'commentText' => $text, 'likeIt' => $request->has('like') ? $request->boolean('like') : $e->likeIt,
                'attempts' => 0, 'lastError' => null, 'statusNote' => 'Commenting now, as you asked', 'lockedUntil' => null]);
            Cache::put(LinkedinPlanner::commentNowKey($this->userId()), $e->id, now()->addMinutes(30));
            $paused = $s->pausedUntil && $s->pausedUntil->gt(LinkedinSetting::now());

            return $this->json(['online' => $s->agentOnline()], $paused
                ? 'Asked, but LinkedIn steps are paused until ' . $s->pausedUntil->format('M j, g:i A') . '. Resume in Settings and it goes out right after.'
                : ($s->agentOnline()
                    ? 'Commenting at the extension\'s next step, within about a minute. It moves to "Commented" when done; this list refreshes by itself.'
                    : 'Asked, but the extension has not checked in recently. It comments as soon as Chrome is open with the extension on.'));
        }
        if ($action === 'skip') {
            if ($e->status === 'commented') {
                return $this->fail('This post was already commented on.');
            }
            $e->update(['status' => 'skipped', 'statusNote' => 'Skipped by you']);

            return $this->json(null, 'Skipped.');
        }
        if ($action === 'draft') {
            // auto: the page asking for a comment that is still blank (it writes them as
            // the list opens); its answer is kept so the comment is ready to approve.
            $auto = $request->boolean('auto');
            if ($auto && trim((string) $e->commentText) !== '') {
                return $this->json(['text' => $e->commentText, 'saved' => true], 'Already written.');
            }
            try {
                $text = (new LinkedinAi($this->settings()))->commentOnPost($e, $this->settings()->engageInstructions);
            } catch (\RuntimeException $ex) {
                if ($auto) {
                    $e->update(['lastError' => mb_substr($ex->getMessage(), 0, 480)]);
                }

                return $this->fail($ex->getMessage(), 422);
            }
            if ($text === LinkedinAi::SKIP || $text === LinkedinAi::NOFIT) {
                $nofit = $text === LinkedinAi::NOFIT;
                if ($auto && in_array($e->status, ['held', 'queued'], true)) {
                    $e->update(['status' => 'skipped', 'statusNote' => LinkedinEngage::skipNote($text)]);

                    return $this->json(['text' => '', 'skipped' => true], $nofit
                        ? 'The AI skipped a post it could not naturally tie to what you offer.'
                        : 'The AI skipped a post that is not one to comment on.');
                }

                return $this->fail($nofit
                    ? 'The AI found no natural way to bring in what you offer on this post. Skip it, write your own, or set "Bring in what you offer" to "Only when the post is about something I help with".'
                    : 'The AI thinks this post is not one to comment on (sensitive, an ad, or nothing to add). Skip it or write your own.');
            }
            $saved = false;
            if (in_array($e->status, ['held', 'queued'], true) && trim((string) $e->commentText) === '') {
                $e->update(['commentText' => $text, 'attempts' => 0, 'lastError' => null, 'statusNote' => LinkedinEngage::writtenNote($e)]);
                $saved = true;
            }

            return $this->json(['text' => $text, 'saved' => $saved], 'Draft written; check it, then approve.');
        }

        return $this->fail('Unknown action.');
    }

    /**
     * How the last "Check posts now" is going: people looked at, posts found,
     * how many are left, and why it may be stuck (Chrome closed, LinkedIn
     * paused). Null when it was never pressed (or over a day ago).
     *
     * @return array{asked: int, left: int, looked: int, failed: int, found: int, done: bool, stuck: ?string, text: string}|null
     */
    private function round(LinkedinSetting $s): ?array
    {
        $round = Cache::get(LinkedinPlanner::engageNowKey($s->usersId) . '-round');
        if (! is_array($round) || empty($round['at'])) {
            return null;
        }
        $since = Carbon::parse($round['at'], LinkedinSetting::TZ);
        $now = LinkedinSetting::now();
        $left = (int) Cache::get(LinkedinPlanner::engageNowKey($s->usersId), 0);
        $checks = LinkedinAgentTask::active()->forUser($s->usersId)->whereIn('type', ['fetch_profile_posts', 'read_feed'])->where('leasedAt', '>=', $since);
        $looked = (clone $checks)->where('type', 'fetch_profile_posts')->where('status', 'done')->count();
        $feeds = (clone $checks)->where('type', 'read_feed')->where('status', 'done')->count();
        $failed = (clone $checks)->whereIn('status', ['failed', 'expired'])->count();
        $running = (clone $checks)->where('status', 'leased')->exists();
        $found = LinkedinEngagement::active()->forUser($s->usersId)->where('created_at', '>=', $since)->count();
        $stopped = ! empty($round['stopped']);
        $done = $stopped || ($left === 0 && ! $running);

        $stuck = null;
        if (! $done) {
            if ($s->pausedUntil && $s->pausedUntil->gt($now)) {
                $stuck = 'LinkedIn steps are paused until ' . $s->pausedUntil->format('M j, g:i A') . ($s->pauseReason ? ': ' . $s->pauseReason : '.') . ' Resume in Settings.';
            } elseif (! $s->agentOnline()) {
                $stuck = 'The Chrome extension has not checked in since ' . ($s->agentLastSeenAt ? $s->agentLastSeenAt->format('M j, g:i A') : 'it was connected')
                    . '. Open Chrome, stay signed in to LinkedIn, and check the extension is on (after updating it, press reload in chrome://extensions).';
            }
        }

        $posts = number_format($found) . ' ' . ($found === 1 ? 'post' : 'posts') . ' to comment on';
        if ($done && ! $stopped && $looked === 0 && $feeds === 0 && $failed === 0) {
            return ['asked' => (int) $round['asked'], 'left' => 0, 'looked' => 0, 'failed' => 0, 'found' => $found, 'done' => true,
                'stuck' => 'not picked up', 'at' => $since->format('g:i A'),
                'text' => 'Nobody was looked at: the Chrome extension did not pick it up within the hour. Check Chrome is open and signed in to LinkedIn and the extension is on, then press it again.'];
        }
        $what = implode(' and ', array_filter([
            $looked ? 'looked at ' . number_format($looked) . ' ' . ($looked === 1 ? 'person' : 'people') : null,
            $feeds ? 'read your feed' . ($feeds > 1 ? ' ' . $feeds . ' times' : '') : null,
        ])) ?: 'nothing read yet';
        $text = $stopped
            ? 'Stopped by you at ' . Carbon::parse($round['stopped'], LinkedinSetting::TZ)->format('g:i A') . ' (' . $what . '), and found ' . $posts . '.'
            : ($done
            ? ucfirst($what) . ', and found ' . $posts . '.'
                . ($found === 0 ? ' Nothing new had been posted; most people post rarely.' : ' ' . ($found === 1 ? 'It is' : 'They are') . ' in the list below.')
            : 'Done ' . min((int) $round['asked'], $looked + $feeds + $failed) . ' of ' . number_format((int) $round['asked']) . ' so far (' . $what . '), found ' . $posts
                . ($running ? '; on the next one now' : '') . '.');
        if ($failed > 0) {
            $text .= ' ' . $failed . ' could not be read.';
        }
        if ($stuck) {
            $text .= ' ' . $stuck;
        }

        return ['asked' => (int) $round['asked'], 'left' => $stopped ? 0 : $left, 'looked' => $looked, 'failed' => $failed, 'found' => $found,
            'done' => $done, 'stopped' => $stopped, 'stuck' => $stuck, 'text' => $text, 'at' => $since->format('g:i A')];
    }

    /**
     * Stops the running "Check posts now": nothing more is looked at. A step the
     * extension is already doing finishes (it cannot be called back mid-way).
     */
    public function checkStop()
    {
        $key = LinkedinPlanner::engageNowKey($this->userId());
        $round = Cache::get($key . '-round');
        if ((int) Cache::get($key, 0) === 0 || ! is_array($round)) {
            return $this->json(['round' => $this->round($this->settings())], 'Nothing is running.');
        }
        Cache::forget($key);
        Cache::put($key . '-round', $round + ['stopped' => LinkedinSetting::now()->format('Y-m-d H:i:s')], now()->addDay());

        return $this->json(['round' => $this->round($this->settings())], 'Stopped. Nothing more is looked at; a step already under way finishes by itself.');
    }

    /** Profile checks used up and the feed cannot be read now: why, and what gives more. */
    private function whyLimit(LinkedinSetting $s, Carbon $now): string
    {
        $text = 'Today\'s ' . (int) $s->dailyPostChecks . ' profile checks are used up (looking at people one by one finds few posts: most people post rarely).';
        if (! $s->engageContacts) {
            return $text . ' Switch on "Comment on my connections\' posts" below to also find posts in your feed.';
        }
        if (version_compare((string) ($s->agentVersion ?: '0'), LinkedinPlanner::FEED_VERSION, '<')) {
            return $text . ' To find many more, update the Chrome extension to version ' . LinkedinPlanner::FEED_VERSION
                . ' (download it again in Settings, copy it over the old folder, press reload in chrome://extensions): it then reads your feed, where your connections\' fresh posts are.';
        }
        $reads = LinkedinPlanner::usage($s)['feedReadsToday'];
        if ($reads >= LinkedinPlanner::FEED_READS_A_DAY) {
            return $text . ' Your feed was also read ' . $reads . ' times today, the most a day. More tomorrow.';
        }

        return $text . ' Your feed was read a few minutes ago; press again in about 5 minutes to read it again.';
    }

    /**
     * Why "Check posts now" found nobody to look at, with the numbers.
     *
     * @return array{0: string, 1: bool} the reason, and whether it is a problem to fix
     */
    private function whyNobody(LinkedinSetting $s, Carbon $now): array
    {
        $campaigns = LinkedinCampaign::active()->forUser($s->usersId)->running()->where('engageMode', '!=', 'off')->get(['id', 'engageMode']);
        $stage = LinkedinPlanner::engageStage($s);
        $atStage = $stage ? (clone $stage)->count() : 0;
        $contacts = $s->engageContacts
            ? LinkedinContact::active()->forUser($s->usersId)->whereNotIn('profileId', LinkedinProspect::where('usersId', $s->usersId)->select('profileId'))
            : null;
        $known = $contacts ? (clone $contacts)->count() : 0;
        $update = ! LinkedinPlanner::extensionReadsContacts($s)
            ? 'update the Chrome extension to version ' . LinkedinPlanner::CONTACTS_VERSION . ' (download it again in Settings) so it can read all your connections, not just the newest'
            : null;

        if ($atStage === 0 && $known === 0) {
            // First why the campaigns give nobody, then what the connections can do.
            $inCampaigns = LinkedinProspect::active()->forUser($s->usersId)->whereIn('campaignId', $campaigns->pluck('id'))->count();
            if ($campaigns->isEmpty()) {
                $why = 'No running campaign is set to comment on its people\'s posts (open a campaign in Campaigns and choose "Comment on their posts").';
            } elseif ($campaigns->pluck('engageMode')->unique()->values()->all() === ['after']) {
                $why = 'Nobody in your Engage campaigns has accepted a connect request yet, and they are set to comment "' . LinkedinCampaign::ENGAGE_MODES['after'] . '"'
                    . ' (' . number_format($inCampaigns) . ' ' . ($inCampaigns === 1 ? 'person is' : 'people are') . ' still waiting or invited). To comment on their posts before they accept,'
                    . ' edit the campaign in Campaigns and pick "' . LinkedinCampaign::ENGAGE_MODES['both'] . '".';
            } else {
                $why = 'Nobody in your Engage campaigns is at the stage they comment at yet (' . number_format($inCampaigns) . ' ' . ($inCampaigns === 1 ? 'person' : 'people')
                    . ' in them). Check "Comment on their posts" on each campaign in Campaigns, or let the campaigns find more people.';
            }
            if (! $s->engageContacts) {
                return [$why . ' Or switch on "Comment on my connections\' posts" below.', true];
            }
            if ($update) {
                return [$why . ' No connections of yours have been read yet either: to comment on their posts meanwhile, ' . $update . '.', true];
            }

            return [$why . ' Your connections are read in the next few minutes, so try again shortly.', false];
        }

        $since = $now->copy()->subDays(5);
        $checks = LinkedinAgentTask::active()->forUser($s->usersId)->where('type', 'fetch_profile_posts')->where('leasedAt', '>=', $since);
        $failed = (clone $checks)->whereIn('status', ['failed', 'expired'])->count();
        if ($failed > 0 && ! (clone $checks)->where('status', 'done')->exists()) {
            $last = (clone $checks)->whereIn('status', ['failed', 'expired'])->orderByDesc('id')->first();

            return ['Every post check in the last 5 days failed (' . $failed . '), and a person whose check failed waits 5 days before the next try. The extension said: "'
                . Str::limit((string) ($last->error ?: $last->errorCode ?: 'no reason given'), 200) . '". Engage needs a fix before it can work: pass this message on to get it fixed.', true];
        }

        // When the first of them can be looked at again.
        $restOf = fn ($p) => collect([$p->postsCheckedAt?->copy()->addDays(5), $p->lastEngagedAt?->copy()->addDays(10)])->filter()->max();
        $free = collect()
            ->merge($stage ? (clone $stage)->limit(5000)->get(['postsCheckedAt', 'lastEngagedAt'])->map($restOf) : [])
            ->merge($contacts ? (clone $contacts)->limit(5000)->get(['postsCheckedAt', 'lastEngagedAt'])->map($restOf) : [])
            ->filter()->min();
        $found = LinkedinEngagement::active()->forUser($s->usersId)->where('created_at', '>=', $since)->count();
        $days = (int) $s->engageMaxPostAgeDays;
        $tips = [];
        if ($days < 14) {
            $tips[] = 'raise "Posts from the last (days)" below to 14';
        }
        if ($campaigns->contains(fn ($c) => $c->engageMode !== 'both')) {
            $tips[] = 'set every campaign to "' . LinkedinCampaign::ENGAGE_MODES['both'] . '"';
        }
        if ($update && $s->engageContacts) {
            $tips[] = $update;
        } elseif (! $s->engageContacts) {
            $tips[] = 'switch on "Comment on my connections\' posts" below';
        }
        $looked = number_format($atStage) . ' ' . ($atStage === 1 ? 'person' : 'people') . ' your campaigns have found so far'
            . ($s->engageContacts && $known > 0 ? ' and all ' . number_format($known) . ' of your connections it knows' : '');

        return ['Nothing is wrong: Engage has already looked at all ' . $looked . ', and rests each one for 5 days (10 after a comment). In the last 5 days it found '
            . number_format($found) . ' fresh ' . ($found === 1 ? 'post' : 'posts') . ' (from the last ' . $days . ' days) worth a comment: most people post rarely.'
            . ($free ? ' The next person can be looked at from ' . $free->format('M j, g:i A') . '.' : '')
            . ' New people are added as connect requests go out, so there are more each active day.'
            . ($tips ? ' For more to comment on now: ' . implode('; ', $tips) . '.' : ''), false];
    }

    /**
     * "Check posts now": the extension looks at a few target customers' recent
     * posts at its next steps, whatever the hours and today's plan. The comments
     * the AI writes for them still go out at today's planned times.
     */
    public function checkNow()
    {
        if (! $this->installed()) {
            return $this->fail('The LinkedIn tables are not installed yet.', 503);
        }
        $s = $this->settings();
        if (! $s->agentTokenHash) {
            return $this->fail('Connect the Chrome extension first (Settings > Chrome extension): it is what reads LinkedIn.');
        }
        $key = LinkedinPlanner::engageNowKey($this->userId());
        if (($left = (int) Cache::get($key, 0)) > 0) {
            $round = $this->round($s);

            return $this->json(['left' => $left, 'round' => $round], 'Still on your last "Check posts now". ' . ($round['text'] ?? ''));
        }
        $now = LinkedinSetting::now();
        // The campaigns' people first, then the feed, then connections one by one, then reading more connections.
        $checksLeft = max(0, (int) $s->dailyPostChecks - LinkedinPlanner::usage($s)['postChecksToday']);
        $people = LinkedinPlanner::engageProspects($s, $now);
        $profiles = $checksLeft > 0
            ? min($checksLeft, ($people ? $people->count() : 0) + ($s->engageContacts ? LinkedinPlanner::engageContactsFree($s, $now)->count() : 0))
            : 0;
        $feed = LinkedinPlanner::canReadFeed($s, $now, true);
        $canRead = LinkedinPlanner::canReadContacts($s, $now);
        if ($profiles === 0 && ! $feed && ! $canRead) {
            if ($checksLeft === 0) {
                return $this->json(['count' => 0, 'online' => $s->agentOnline()], $this->whyLimit($s, $now));
            }
            [$why, $problem] = $this->whyNobody($s, $now);

            // Everyone already looked at is how it is meant to work, not an error: said as information.
            return $problem ? $this->fail($why) : $this->json(['count' => 0, 'online' => $s->agentOnline()], $why);
        }
        $n = ($feed || $canRead) ? LinkedinPlanner::ENGAGE_NOW_PROFILES : min(LinkedinPlanner::ENGAGE_NOW_PROFILES, $profiles);
        Cache::put($key, $n, now()->addHour());
        // What this round finds, shown above the list until the next one.
        Cache::put(LinkedinPlanner::engageNowKey($this->userId()) . '-round', ['at' => $now->format('Y-m-d H:i:s'), 'asked' => $n], now()->addDay());

        $who = 'posts to comment on: ' . $n . ' ' . ($n === 1 ? 'step' : 'steps') . ', your prospects first, then ' . ($feed ? 'your feed and ' : '') . 'your connections';
        $then = $s->engageEnabled ? ' Comments still go out at today\'s planned times.' : ' Engage is switched off, so no comment goes out until you switch it on.';

        return $this->json(['online' => $s->agentOnline(), 'count' => $n], $s->agentOnline()
            ? 'Looking for ' . $who . ', one about every minute. New comments show here as they are written; this list refreshes by itself.' . $then
            : 'Asked, but the extension has not checked in recently. It looks for ' . $who . ' as soon as Chrome is open with the extension on.' . $then);
    }
}
