<?php

namespace App\Http\Controllers\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinTemplate;
use App\Services\Linkedin\LinkedinAi;
use App\Services\Linkedin\LinkedinDailyPlan;
use App\Services\Linkedin\LinkedinEngage;
use App\Services\Linkedin\LinkedinPlanner;
use Illuminate\Http\Request;

/**
 * LinkedIn > Engage: comments on target customers' posts. The extension reads
 * campaign prospects' recent posts at random; the AI writes a comment specific
 * to the post; they go out at random times through the day (LinkedinDailyPlan).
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
}
