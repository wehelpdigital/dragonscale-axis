<?php

namespace App\Http\Controllers\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinProspect;
use App\Models\LinkedinTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * LinkedIn > Campaigns: who to find (a LinkedIn people search), the connect
 * note, and the messages after they accept.
 */
class LinkedinCampaignsController extends LinkedinController
{
    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Campaigns');
        }
        $templates = LinkedinTemplate::active()->forUser($this->userId())->orderBy('name')->get(['id', 'name', 'kind', 'body']);

        $settings = $this->settings();

        return view('linkedin.campaigns', [
            'settings' => $settings,
            'templates' => $templates,
            'engageModes' => LinkedinCampaign::ENGAGE_MODES,
            'status' => \App\Services\Linkedin\LinkedinPlanner::status($settings),
            'hasAi' => $settings->hasAi(),
        ]);
    }

    /** Every campaign with its numbers. */
    public function data()
    {
        if (! $this->installed()) {
            return $this->fail('The LinkedIn tables are not installed yet.', 503);
        }
        $campaigns = LinkedinCampaign::active()->forUser($this->userId())->orderByDesc('id')->get();
        $stats = LinkedinProspect::active()->forUser($this->userId())->whereIn('campaignId', $campaigns->pluck('id'))
            ->select('campaignId', 'status', DB::raw('COUNT(*) as n'))->groupBy('campaignId', 'status')->get()
            ->groupBy('campaignId');
        $names = LinkedinTemplate::active()->forUser($this->userId())->pluck('name', 'id');

        return $this->json($campaigns->map(function (LinkedinCampaign $c) use ($stats, $names) {
            $counts = collect($stats[$c->id] ?? [])->pluck('n', 'status')->map(fn ($n) => (int) $n);
            $total = (int) $counts->sum();

            return array_merge($c->only(['id', 'name', 'status', 'searchUrl', 'searchKeywords', 'searchTitle', 'searchNetwork', 'excludeKeywords',
                'maxProspects', 'nextSearchPage', 'searchExhausted', 'inviteTemplateId', 'inviteAi', 'sendWithoutNote', 'messageTemplateId', 'messageAi', 'messageDelayHours',
                'followupTemplateId', 'followupDelayDays', 'engageMode', 'notes']), [
                'engageLabel' => LinkedinCampaign::ENGAGE_MODES[$c->engageMode] ?? $c->engageMode,
                'statusLabel' => LinkedinCampaign::STATUSES[$c->status] ?? $c->status,
                'statusBadge' => LinkedinCampaign::STATUS_BADGES[$c->status] ?? 'bg-secondary',
                'inviteTemplate' => $c->inviteAi ? 'Personal note by the AI' : ($names[$c->inviteTemplateId] ?? null),
                'messageTemplate' => $c->messageAi ? 'Personal message by the AI' : ($names[$c->messageTemplateId] ?? null),
                'followupTemplate' => $names[$c->followupTemplateId] ?? null,
                'lastSearched' => $c->lastSearchedAt ? $c->lastSearchedAt->format('M j, g:i A') : null,
                'counts' => [
                    'total' => $total,
                    'new' => (int) ($counts['new'] ?? 0),
                    'invited' => (int) ($counts['invited'] ?? 0),
                    'connected' => (int) (($counts['connected'] ?? 0) + ($counts['messaged'] ?? 0) + ($counts['followed_up'] ?? 0) + ($counts['replied'] ?? 0)),
                    'messaged' => (int) (($counts['messaged'] ?? 0) + ($counts['followed_up'] ?? 0) + ($counts['replied'] ?? 0)),
                    'replied' => (int) ($counts['replied'] ?? 0),
                    'skipped' => (int) (($counts['skipped'] ?? 0) + ($counts['failed'] ?? 0) + ($counts['withdrawn'] ?? 0)),
                ],
            ]);
        })->values());
    }

    public function save(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The LinkedIn tables are not installed yet.', 503);
        }
        $validator = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'name' => 'required|string|max:150',
            'searchMode' => 'required|in:builder,url',
            'searchUrl' => 'nullable|required_if:searchMode,url|string|max:4000',
            'searchKeywords' => 'nullable|string|max:255',
            'searchTitle' => 'nullable|string|max:255',
            'searchNetwork' => 'nullable|array',
            'searchNetwork.*' => 'in:F,S,O',
            'excludeKeywords' => 'nullable|string|max:2000',
            'maxProspects' => 'required|integer|min:1|max:5000',
            'inviteTemplateId' => ['nullable', 'regex:/^(ai|\d+)$/'],
            'sendWithoutNote' => 'nullable|boolean',
            'messageTemplateId' => ['nullable', 'regex:/^(ai|\d+)$/'],
            'messageDelayHours' => 'required|integer|min:0|max:336',
            'followupTemplateId' => 'nullable|integer',
            'followupDelayDays' => 'required|integer|min:1|max:60',
            'engageMode' => 'nullable|in:' . implode(',', array_keys(LinkedinCampaign::ENGAGE_MODES)),
            'notes' => 'nullable|string|max:2000',
        ], [
            'name.required' => 'Give the campaign a name.',
            'searchUrl.required_if' => 'Paste the address of a LinkedIn people search.',
            'maxProspects.max' => 'A campaign can hold up to 5,000 people.',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $network = array_values(array_intersect(['F', 'S', 'O'], (array) $request->input('searchNetwork', ['S', 'O'])));
        if ($request->input('searchMode') === 'builder') {
            if (trim((string) $request->input('searchKeywords')) === '' && trim((string) $request->input('searchTitle')) === '') {
                return $this->fail('Type some keywords or a job title to search for.');
            }
            $url = LinkedinCampaign::buildSearchUrl($request->input('searchKeywords'), $request->input('searchTitle'), $network ?: ['S', 'O']);
        } else {
            $url = trim((string) $request->input('searchUrl'));
            if (! LinkedinCampaign::isSearchUrl($url)) {
                return $this->fail(str_contains($url, '/sales/')
                    ? 'Sales Navigator searches are not supported. Make the same search on regular LinkedIn (People results) and paste that address.'
                    : 'That is not a LinkedIn people search. On LinkedIn, search for people, set the filters, then copy the address from the browser bar.');
            }
        }

        $inviteAi = $request->input('inviteTemplateId') === 'ai';
        $messageAi = $request->input('messageTemplateId') === 'ai';
        if (($inviteAi || $messageAi) && ! $this->settings()->hasAi()) {
            return $this->fail('Set up the AI in LinkedIn > Settings first, so it can write the ' . ($inviteAi ? 'notes' : 'messages') . '.');
        }
        foreach (['inviteTemplateId' => 'invite_note', 'messageTemplateId' => 'message', 'followupTemplateId' => 'message'] as $field => $kind) {
            $id = $request->input($field);
            if ($id && $id !== 'ai' && ! LinkedinTemplate::active()->forUser($this->userId())->where('id', $id)->exists()) {
                return $this->fail('One of the chosen messages no longer exists.');
            }
        }

        $campaign = $request->filled('id')
            ? LinkedinCampaign::active()->forUser($this->userId())->find((int) $request->input('id'))
            : new LinkedinCampaign(['usersId' => $this->userId(), 'status' => 'draft', 'delete_status' => 'active']);
        if (! $campaign) {
            return $this->fail('Campaign not found.', 404);
        }
        $searchChanged = $campaign->exists && $campaign->searchUrl !== $url;

        $campaign->fill([
            'name' => trim((string) $request->input('name')),
            'searchUrl' => $url,
            'searchKeywords' => $request->input('searchMode') === 'builder' ? (trim((string) $request->input('searchKeywords')) ?: null) : null,
            'searchTitle' => $request->input('searchMode') === 'builder' ? (trim((string) $request->input('searchTitle')) ?: null) : null,
            'searchNetwork' => implode(',', $network ?: ['S', 'O']),
            'excludeKeywords' => trim((string) $request->input('excludeKeywords')) ?: null,
            'maxProspects' => (int) $request->input('maxProspects'),
            'inviteTemplateId' => $inviteAi ? null : ($request->input('inviteTemplateId') ?: null),
            'inviteAi' => $inviteAi,
            'sendWithoutNote' => $request->boolean('sendWithoutNote', true),
            'messageTemplateId' => $messageAi ? null : ($request->input('messageTemplateId') ?: null),
            'messageAi' => $messageAi,
            'messageDelayHours' => (int) $request->input('messageDelayHours'),
            'followupTemplateId' => $request->input('followupTemplateId') ?: null,
            'followupDelayDays' => (int) $request->input('followupDelayDays'),
            'engageMode' => (string) $request->input('engageMode', $campaign->engageMode ?: 'off'),
            'notes' => trim((string) $request->input('notes')) ?: null,
        ]);
        if (! $campaign->exists || $searchChanged) {
            // A new search starts from its first page.
            $campaign->fill(['nextSearchPage' => 1, 'searchExhausted' => false]);
        }
        $campaign->save();

        return $this->json(['id' => $campaign->id], $searchChanged ? 'Saved. The new search starts from its first page.' : 'Campaign saved.');
    }

    /**
     * An example of the AI's personal connect note (or, with kind=message, its welcome message once
     * they accept), for one of this campaign's people. Nothing is saved.
     */
    public function aiNote(Request $request)
    {
        $s = $this->settings();
        $welcome = $request->input('kind') === 'message';
        if (! $s->hasAi()) {
            return $this->fail('Set up the AI in LinkedIn > Settings first, so it can write the ' . ($welcome ? 'messages' : 'notes') . '.');
        }
        $campaign = LinkedinCampaign::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $campaign) {
            return $this->fail('Save the campaign first: the example is written for one of its people.');
        }
        $people = fn () => LinkedinProspect::active()->forUser($this->userId())->where('campaignId', $campaign->id);
        $p = $welcome
            ? ($people()->where('status', 'connected')->orderByDesc('connectedAt')->first() ?? $people()->whereIn('status', ['invited', 'new'])->orderByDesc('id')->first())
            : $people()->where('status', 'new')->orderBy('id')->first();
        $p = $p ?? $people()->orderByDesc('id')->first();
        if (! $p) {
            return $this->fail('This campaign has found nobody yet. Press "Search now", then try again.');
        }
        try {
            $ai = new \App\Services\Linkedin\LinkedinAi($s);
            $note = $welcome ? $ai->welcomeMessage($p, $campaign) : $ai->inviteNote($p, $campaign);
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        return $this->json(['note' => $note, 'who' => $p->displayName(), 'headline' => $p->headline, 'length' => mb_strlen($note),
            'max' => $welcome ? \App\Services\Linkedin\LinkedinAi::WELCOME_MAX : \App\Services\Linkedin\LinkedinAi::NOTE_MAX],
            'An example for ' . $p->displayName() . '. Each person gets their own.');
    }

    public function status(Request $request)
    {
        $campaign = LinkedinCampaign::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $campaign) {
            return $this->fail('Campaign not found.', 404);
        }
        $status = (string) $request->input('status');
        if (! in_array($status, ['active', 'paused', 'done'], true)) {
            return $this->fail('Unknown status.');
        }
        if ($status === 'active' && $campaign->searchExhausted && ! $campaign->prospects()->where('status', 'new')->exists()) {
            $campaign->update(['searchExhausted' => false]);
        }
        $campaign->update(['status' => $status]);
        $settings = $this->settings();
        $hint = $status === 'active' && ! $settings->outreachEnabled ? ' Outreach is switched off in Settings, so nothing is sent until you switch it on.' : '';

        return $this->json(['status' => $status], 'Campaign ' . strtolower(LinkedinCampaign::STATUSES[$status]) . '.' . $hint);
    }

    /**
     * "Search now": the extension reads one search page of this campaign at
     * its next check, whatever the hours and switches (it only reads), so a
     * new search can be tried at once.
     */
    public function searchNow(Request $request)
    {
        $campaign = LinkedinCampaign::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $campaign) {
            return $this->fail('Campaign not found.', 404);
        }
        $s = $this->settings();
        if (! $s->agentTokenHash) {
            return $this->fail('Connect the Chrome extension first (Settings > Chrome extension): it is what reads LinkedIn.');
        }
        if ($campaign->searchExhausted && $campaign->prospects()->exists()) {
            return $this->fail('This search is finished: every page has been read. Edit the campaign to search for someone else.');
        }
        $usage = \App\Services\Linkedin\LinkedinPlanner::usage($s);
        if ($usage['searchesToday'] >= (int) $s->dailySearchLimit) {
            return $this->fail('Today\'s search limit (' . (int) $s->dailySearchLimit . ' pages) is used up. Raise it in Settings > Safety limits, or try again tomorrow.');
        }
        \Illuminate\Support\Facades\Cache::put(\App\Services\Linkedin\LinkedinPlanner::searchNowKey($this->userId()), $campaign->id, now()->addMinutes(30));

        return $this->json(['online' => $s->agentOnline()], $s->agentOnline()
            ? 'Asked. The extension searches within about a minute; this page refreshes by itself.'
            : 'Asked, but the extension has not checked in recently. It searches as soon as Chrome is open with the extension on.');
    }

    /**
     * "Check who accepted" (Campaigns, Prospects): the extension reads the newest
     * connections at its next check, whatever the hours and switches (it only
     * reads), page after page until they are older than the oldest invite still
     * waiting, and marks everyone who accepted.
     */
    public function checkAccepted()
    {
        $s = $this->settings();
        if (! $s->agentTokenHash) {
            return $this->fail('Connect the Chrome extension first (Settings > Chrome extension): it is what reads LinkedIn.');
        }
        $now = \App\Models\LinkedinSetting::now();
        $waiting = \App\Services\Linkedin\LinkedinPlanner::waitingInvites($s, $now)->count();
        if ($waiting === 0) {
            return $this->fail('Nobody invited in the last 60 days is still waiting, so there is nobody to check.');
        }
        $key = \App\Services\Linkedin\LinkedinPlanner::acceptedNowKey($this->userId());
        \Illuminate\Support\Facades\Cache::put($key, ['start' => 0, 'pagesLeft' => \App\Services\Linkedin\LinkedinPlanner::ACCEPTED_NOW_PAGES, 'found' => 0, 'read' => 0], now()->addMinutes(30));
        \Illuminate\Support\Facades\Cache::put($key . '-state', ['askedAt' => $now->format('Y-m-d H:i:s')], now()->addMinutes(30));
        \Illuminate\Support\Facades\Cache::forget($key . '-result');

        return $this->json(['online' => $s->agentOnline(), 'waiting' => $waiting], $s->agentOnline()
            ? 'Asked. The extension checks your newest connections within about a minute for the ' . $waiting . ' people still waiting.'
            : 'Asked, but the extension has not checked in recently. It checks as soon as Chrome is open with the extension on.');
    }

    /** How "Check who accepted" is going: running, or its result. */
    public function checkAcceptedStatus()
    {
        $key = \App\Services\Linkedin\LinkedinPlanner::acceptedNowKey($this->userId());

        return $this->json([
            'running' => \Illuminate\Support\Facades\Cache::has($key . '-state'),
            'result' => \Illuminate\Support\Facades\Cache::get($key . '-result'),
            'lastCheckedAt' => optional($this->settings()->lastConnectionsCheckAt)->format('M j, g:i A'),
        ]);
    }

    public function delete(Request $request)
    {
        $campaign = LinkedinCampaign::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $campaign) {
            return $this->fail('Campaign not found.', 404);
        }
        $campaign->update(['delete_status' => 'deleted', 'status' => 'done']);
        // People not yet invited go with it; anyone already contacted stays in Prospects (and is never invited twice).
        LinkedinProspect::active()->forUser($this->userId())->where('campaignId', $campaign->id)->where('status', 'new')->update(['delete_status' => 'deleted']);

        return $this->json(null, 'Campaign deleted.');
    }
}
