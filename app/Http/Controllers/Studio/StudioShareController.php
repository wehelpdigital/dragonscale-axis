<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioProfileShares;
use App\Services\Studio\StudioShareExtension;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * "Share to my Facebook profile": the settings, the extension's key and
 * download, a test run that posts nothing, and the buttons on each share
 * (approve with edited words, share now, skip, write again, mark shared).
 */
class StudioShareController extends StudioBaseController
{
    private function settings(): StudioShareSetting
    {
        return StudioShareSetting::for($this->uid());
    }

    public function save(Request $request)
    {
        if (! StudioProfileShares::installed()) {
            return $this->fail('Sharing is not installed yet (php artisan migrate).');
        }
        $v = Validator::make($request->all(), [
            'enabled' => 'nullable|boolean',
            'reviewFirst' => 'nullable|boolean',
            'allBrands' => 'nullable|boolean',
            'brandIds' => 'nullable|array',
            'brandIds.*' => 'integer',
            'delayMin' => 'required|integer|min:5|max:720',
            'delayMax' => 'required|integer|min:5|max:1440',
            'dayStart' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'dayEnd' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'dailyMax' => 'required|integer|min:1|max:10',
            'voice' => 'nullable|string|max:1500',
        ], [
            'delayMin.min' => 'Wait at least 5 minutes after the Page post.',
            'dayStart.regex' => 'Pick the time sharing may start.',
            'dayEnd.regex' => 'Pick the time sharing stops.',
            'dailyMax.max' => 'Ten shares a day is the most (keep it low: it looks natural).',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        if ((int) $request->input('delayMax') < (int) $request->input('delayMin')) {
            return $this->fail('The longest wait must be at least the shortest one.');
        }
        if ($request->input('dayEnd') <= $request->input('dayStart')) {
            return $this->fail('Sharing must stop later in the day than it starts.');
        }
        $s = $this->settings();
        $enabled = $request->boolean('enabled');
        $s->update([
            'enabled' => $enabled,
            'reviewFirst' => $request->boolean('reviewFirst'),
            'brandIds' => $request->boolean('allBrands') ? null : array_values(array_unique(array_map('intval', (array) $request->input('brandIds', [])))),
            'delayMin' => (int) $request->input('delayMin'),
            'delayMax' => (int) $request->input('delayMax'),
            'dayStart' => (string) $request->input('dayStart'),
            'dayEnd' => (string) $request->input('dayEnd'),
            'dailyMax' => (int) $request->input('dailyMax'),
            'voice' => trim((string) $request->input('voice')) ?: null,
            // switching it back on does not share what went up while it was off
            'activeSince' => $enabled && ! $s->enabled ? StudioShareSetting::now() : $s->activeSince,
        ]);

        return $this->ok(null, $enabled ? 'Saved. New Facebook Page posts will be shared to your profile.' : 'Saved. Sharing to your profile is off.');
    }

    public function token()
    {
        if (! StudioProfileShares::installed()) {
            return $this->fail('Sharing is not installed yet (php artisan migrate).');
        }
        $token = $this->settings()->issueAgentToken();

        return $this->ok(['token' => $token], 'New key made. Paste it into the extension; an older key no longer works.');
    }

    public function download()
    {
        try {
            $path = StudioShareExtension::zip(url('/'));
        } catch (\RuntimeException $e) {
            return redirect()->to(route('studio-settings.index') . '#share')->with('error', $e->getMessage());
        }

        return response()->download($path, StudioShareExtension::FOLDER_IN_ZIP . '-' . StudioShareExtension::version() . '.zip')->deleteFileAfterSend(true);
    }

    /** "Try it without posting": the extension opens a Page post, fills in the share and does NOT press Post. */
    public function test(Request $request)
    {
        $s = $this->settings();
        if (! $s->paired()) {
            return $this->fail('Make the extension key and connect the extension first.');
        }
        $url = trim((string) $request->input('url'));
        if ($url === '') {
            $url = (string) StudioPostTarget::active()->forUser($this->uid())->where('platform', 'facebook')->where('status', 'published')
                ->whereNotNull('externalUrl')->orderByDesc('publishedAt')->value('externalUrl');
        }
        if ($url === '' || ! preg_match('#^https://(www\.|m\.|web\.)?facebook\.com/#i', $url)) {
            return $this->fail($url === '' ? 'No Facebook Page post has gone out from the Studio yet. Paste the address of any Facebook post to try it on.' : 'Paste the address of a Facebook post (https://www.facebook.com/...).');
        }
        $s->forceFill(['testUrl' => mb_substr($url, 0, 500), 'testRequestedAt' => StudioShareSetting::now(), 'testStartedAt' => null, 'testResult' => null])->save();

        return $this->ok(null, $s->agentOnline()
            ? 'The extension tries it at its next check (within a minute). Nothing is posted.'
            : 'Queued. The extension has not checked in for a while: open Chrome (signed in to Facebook) and it runs at its next check.');
    }

    public function status()
    {
        $s = $this->settings();

        return $this->ok([
            'online' => $s->agentOnline(),
            'seen' => optional($s->agentSeenAt)->diffForHumans(),
            'version' => $s->agentVersion,
            'state' => $s->agentState,
            'stateMessage' => $s->agentMessage,
            'testWaiting' => (bool) $s->testRequestedAt,
            'testRunning' => (bool) $s->testStartedAt,
            'test' => $s->testResult,
        ]);
    }

    /** {id, action: approve|now|skip|done|rewrite, caption?} */
    public function action(Request $request)
    {
        $share = StudioProfileShare::active()->forUser($this->uid())->find((int) $request->input('id'));
        if (! $share) {
            return $this->fail('That share was not found.', 404);
        }
        $caption = $request->has('caption') ? (string) $request->input('caption') : null;
        try {
            $message = StudioProfileShares::act($share, $this->settings(), (string) $request->input('action'), $caption);
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        return $this->ok($share->fresh()->toRow(), $message);
    }
}
