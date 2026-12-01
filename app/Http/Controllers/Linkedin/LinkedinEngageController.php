<?php

namespace App\Http\Controllers\Linkedin;

use App\Models\LinkedinAgentTask;
use App\Models\LinkedinCampaign;
use App\Models\LinkedinContact;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Models\LinkedinTemplate;
use App\Services\Linkedin\LinkedinAi;
use App\Services\Linkedin\LinkedinDailyPlan;
use App\Services\Linkedin\LinkedinEngage;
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
            'contactsVersion' => LinkedinPlanner::CONTACTS_VERSION,
        ]);
    }

    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The LinkedIn tables are not installed yet.', 503);
        }
        $tab = (string) $request->query('tab', 'review');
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
            ])->values(),
            'counts' => [
                'review' => (int) ($counts['held'] ?? 0),
                'queued' => (int) ($counts['queued'] ?? 0),
                'commented' => (int) ($counts['commented'] ?? 0),
                'other' => (int) (($counts['skipped'] ?? 0) + ($counts['failed'] ?? 0)),
            ],
        ]);
    }

    /** approve (with the text as edited) | skip | draft (ask the AI now) */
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
            return $this->json(['left' => $left], 'Already on it: ' . $left . ' more ' . ($left === 1 ? 'person' : 'people') . ' to look at.');
        }
        $now = LinkedinSetting::now();
        // The campaigns' people first, then the admin's own connections, then reading more connections.
        $people = LinkedinPlanner::engageProspects($s, $now);
        $waiting = ($people ? $people->count() : 0) + ($s->engageContacts ? LinkedinPlanner::engageContactsFree($s, $now)->count() : 0);
        $canRead = LinkedinPlanner::canReadContacts($s, $now);
        if ($waiting === 0 && ! $canRead) {
            [$why, $problem] = $this->whyNobody($s, $now);

            // Everyone already looked at is how it is meant to work, not an error: said as information.
            return $problem ? $this->fail($why) : $this->json(['count' => 0, 'online' => $s->agentOnline()], $why);
        }
        $checksLeft = (int) $s->dailyPostChecks - LinkedinPlanner::usage($s)['postChecksToday'];
        if ($checksLeft <= 0) {
            return $this->fail('Today\'s ' . (int) $s->dailyPostChecks . ' profile checks are used up. Raise "Profiles looked at a day" below, or try again tomorrow.');
        }
        $n = min(LinkedinPlanner::ENGAGE_NOW_PROFILES, $checksLeft, $canRead ? LinkedinPlanner::ENGAGE_NOW_PROFILES : $waiting);
        Cache::put($key, $n, now()->addHour());

        $who = $n . ' ' . ($n === 1 ? 'person\'s' : 'people\'s') . ' recent posts (your prospects first, then your connections)';
        $then = $s->engageEnabled ? ' Comments still go out at today\'s planned times.' : ' Engage is switched off, so no comment goes out until you switch it on.';

        return $this->json(['online' => $s->agentOnline(), 'count' => $n], $s->agentOnline()
            ? 'Looking at ' . $who . ', one about every minute. New comments show here as they are written; this list refreshes by itself.' . $then
            : 'Asked, but the extension has not checked in recently. It looks at ' . $who . ' as soon as Chrome is open with the extension on.' . $then);
    }
}
