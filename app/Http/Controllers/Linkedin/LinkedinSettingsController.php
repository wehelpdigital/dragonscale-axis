<?php

namespace App\Http\Controllers\Linkedin;

use App\Models\LinkedinAgentTask;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinAi;
use App\Services\Linkedin\LinkedinExtension;
use App\Services\Linkedin\LinkedinOfficialApi;
use App\Services\Linkedin\LinkedinPlanner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * LinkedIn > Settings: the Chrome extension (download, key, state), the
 * official-API connection for posting, what is switched on, the safety
 * limits and active hours, and the AI.
 */
class LinkedinSettingsController extends LinkedinController
{
    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Settings');
        }
        $settings = $this->settings();

        return view('linkedin.settings', [
            'settings' => $settings,
            'usage' => LinkedinPlanner::usage($settings),
            'plan' => \App\Services\Linkedin\LinkedinDailyPlan::summary($settings),
            'redirect' => route('linkedin-oauth.callback'),
            'providers' => LinkedinSetting::AI_PROVIDERS,
            'defaultModels' => LinkedinSetting::AI_DEFAULT_MODELS,
            'ranges' => LinkedinSetting::LIMIT_RANGES,
            'recentTasks' => LinkedinAgentTask::active()->forUser($settings->usersId)->orderByDesc('id')->limit(15)->get(),
        ]);
    }

    /** section: switches | limits | hours | ai | official */
    public function save(Request $request)
    {
        $s = $this->settings();
        $section = (string) $request->input('section');

        if ($section === 'switches') {
            $comments = $request->boolean('commentsEnabled');
            $s->fill([
                'outreachEnabled' => $request->boolean('outreachEnabled'),
                'engageEnabled' => $request->has('engageEnabled') ? $request->boolean('engageEnabled') : $s->engageEnabled,
                'commentsEnabled' => $comments,
                // Comments written before replies were switched on are never answered automatically.
                'commentsEnabledAt' => $comments ? ($s->commentsEnabled ? $s->commentsEnabledAt : LinkedinSetting::now()) : $s->commentsEnabledAt,
            ])->save();

            return $this->json(null, 'Saved.');
        }

        if ($section === 'limits') {
            // Each form sends the limits it shows; only those change.
            $validator = Validator::make($request->all(), $this->limitRules());
            if ($validator->fails()) {
                return $this->invalid($validator);
            }
            if ($problem = $this->fillLimits($s, $request)) {
                return $this->fail($problem);
            }
            $s->save();

            return $this->json(null, 'Limits saved.');
        }

        if ($section === 'engage') {
            $validator = Validator::make($request->all(), $this->limitRules() + [
                'engageApproval' => 'nullable|in:auto,review',
                'engageInstructions' => 'nullable|string|max:2000',
                'engageServices' => 'nullable|string|max:2000',
                'engageMention' => 'nullable|in:' . implode(',', array_keys(LinkedinSetting::ENGAGE_MENTIONS)),
            ], [
                'engageServices.max' => 'Keep what you offer under 2,000 characters.',
            ]);
            if ($validator->fails()) {
                return $this->invalid($validator);
            }
            if ($problem = $this->fillLimits($s, $request)) {
                return $this->fail($problem);
            }
            if ($request->has('engageEnabled')) {
                $s->engageEnabled = $request->boolean('engageEnabled');
            }
            if ($request->filled('engageApproval')) {
                $s->engageApproval = (string) $request->input('engageApproval');
            }
            if ($request->has('engageLike')) {
                $s->engageLike = $request->boolean('engageLike');
            }
            if ($request->has('engageInstructions')) {
                $s->engageInstructions = trim((string) $request->input('engageInstructions')) ?: null;
            }
            if ($request->has('engageServices')) {
                $s->engageServices = trim((string) $request->input('engageServices')) ?: null;
            }
            if ($request->filled('engageMention')) {
                $s->engageMention = (string) $request->input('engageMention');
            }
            $s->save();
            $hint = $s->engageEnabled && $s->engageApproval === 'auto' && ! $s->hasAi() ? ' Without AI set up, every comment waits for your approval.' : '';
            if ($s->engageMention !== 'off' && $s->engageMentionMode() === 'off') {
                $hint .= ' Write what you offer, so the comments can bring it in.';
            }

            return $this->json(null, 'Engage settings saved.' . $hint);
        }

        if ($section === 'hours') {
            $validator = Validator::make($request->all(), [
                'activeDays' => 'required|array|min:1',
                'activeDays.*' => 'integer|min:1|max:7',
                'activeFrom' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
                'activeTo' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
                'dayOffChance' => 'nullable|integer|min:0|max:50',
            ], ['activeDays.required' => 'Pick at least one day.']);
            if ($validator->fails()) {
                return $this->invalid($validator);
            }
            $days = array_values(array_unique(array_map('intval', (array) $request->input('activeDays'))));
            sort($days);
            $s->fill(['activeDays' => implode(',', $days), 'activeFrom' => $request->input('activeFrom'), 'activeTo' => $request->input('activeTo')]);
            if ($request->filled('dayOffChance')) {
                $s->dayOffChance = (int) $request->input('dayOffChance');
            }
            $s->save();

            return $this->json(null, 'Active hours saved.');
        }

        if ($section === 'ai') {
            $validator = Validator::make($request->all(), [
                'aiProvider' => 'nullable|in:' . implode(',', array_keys(LinkedinSetting::AI_PROVIDERS)),
                'aiApiKey' => 'nullable|string|max:500',
                'aiModel' => 'nullable|string|max:80',
                'aiVoice' => 'nullable|string|max:3000',
            ]);
            if ($validator->fails()) {
                return $this->invalid($validator);
            }
            $provider = $request->input('aiProvider') ?: null;
            $s->aiProvider = $provider;
            $s->aiModel = trim((string) $request->input('aiModel')) ?: null;
            $s->aiVoice = trim((string) $request->input('aiVoice')) ?: null;
            if (trim((string) $request->input('aiApiKey')) !== '') {
                $s->aiApiKey = trim((string) $request->input('aiApiKey'));
            }
            if ($provider === null) {
                $s->aiApiKey = null;
            }
            $s->save();
            if ($s->hasAi()) {
                LinkedinAi::retryFailedDrafts($this->userId()); // the comments a broken key could not write
            }

            return $this->json(['hasKey' => $s->aiApiKey !== null], $provider !== null && $s->aiApiKey === null
                ? 'Saved, but the AI stays off until you add its API key.'
                : 'AI settings saved.');
        }

        if ($section === 'official') {
            $validator = Validator::make($request->all(), [
                'liClientId' => 'nullable|string|max:100',
                'liClientSecret' => 'nullable|string|max:200',
                'liApiVersion' => ['required', 'regex:/^20\d{2}(0[1-9]|1[0-2])$/'],
            ], ['liApiVersion.regex' => 'The API version is a year and month, like 202608.']);
            if ($validator->fails()) {
                return $this->invalid($validator);
            }
            $clientId = trim((string) $request->input('liClientId'));
            if ($clientId !== (string) $s->liClientId && $s->liMemberId) {
                // Another app: the old token belongs to the old one.
                (new LinkedinOfficialApi($s))->disconnect();
            }
            $s->liClientId = $clientId !== '' ? $clientId : null;
            if (trim((string) $request->input('liClientSecret')) !== '') {
                $s->liClientSecret = trim((string) $request->input('liClientSecret'));
            }
            $s->liApiVersion = (string) $request->input('liApiVersion');
            $s->save();

            return $this->json(null, 'Saved. Now press "Connect LinkedIn".');
        }

        return $this->fail('Unknown section.');
    }

    /** @return array<string, string> the limits a form may send, each within its range */
    private function limitRules(): array
    {
        $rules = [];
        foreach (LinkedinSetting::LIMIT_RANGES as $field => [$min, $max]) {
            $rules[$field] = 'sometimes|required|integer|min:' . $min . '|max:' . $max;
        }

        return $rules;
    }

    /** Copies the limits the form sent; returns a problem with them, or null. */
    private function fillLimits(LinkedinSetting $s, Request $request): ?string
    {
        $s->fill($request->only(array_keys(LinkedinSetting::LIMIT_RANGES)));
        if ((int) $s->maxDelaySeconds < (int) $s->minDelaySeconds) {
            return 'The longest pause must be at least the shortest.';
        }
        if ((int) $s->dailyCommentMax < (int) $s->dailyCommentMin) {
            return 'The most comments a day must be at least the fewest.';
        }

        return null;
    }

    /** A new extension key, shown once. The old one stops working. */
    public function token()
    {
        $token = $this->settings()->issueAgentToken();

        return $this->json(['token' => $token], 'New key made. Paste it into the extension; the old key no longer works.');
    }

    /** Lifts a pause (after a security check or the weekly limit). */
    public function resume()
    {
        $this->settings()->forceFill(['pausedUntil' => null, 'pauseReason' => null, 'invitesPausedUntil' => null, 'nextActionAt' => null,
            'agentState' => 'unknown', 'agentMessage' => null])->save();

        return $this->json(null, 'Resumed. The extension carries on at its next check.');
    }

    public function testAi()
    {
        try {
            $answer = (new LinkedinAi($this->settings()))->test();
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        $retried = LinkedinAi::retryFailedDrafts($this->userId());

        return $this->json(['answer' => $answer], 'The AI answered: ' . Str::limit($answer, 120)
            . ($retried > 0 ? ' It is now writing the ' . $retried . ' comment' . ($retried === 1 ? '' : 's') . ' it could not write before.' : ''));
    }

    // ------------------------------------------------------------------
    // Official API (posting)
    // ------------------------------------------------------------------

    public function oauthStart(Request $request)
    {
        $s = $this->settings();
        if (! $s->liClientId || ! $s->liClientSecret) {
            return redirect()->route('linkedin-settings.index')->with('error', 'Save the Client ID and Client Secret of your LinkedIn app first.');
        }
        $state = Str::random(40);
        $request->session()->put('linkedin_oauth_state', $state);

        return redirect()->away((new LinkedinOfficialApi($s))->authorizeUrl($state, route('linkedin-oauth.callback')));
    }

    public function oauthCallback(Request $request)
    {
        $expected = (string) $request->session()->pull('linkedin_oauth_state', '');
        if ($request->filled('error')) {
            return redirect()->route('linkedin-settings.index')->with('error', 'LinkedIn said: ' . Str::limit((string) ($request->input('error_description') ?: $request->input('error')), 200));
        }
        if ($expected === '' || ! hash_equals($expected, (string) $request->input('state'))) {
            return redirect()->route('linkedin-settings.index')->with('error', 'The sign-in could not be matched to this page. Press "Connect LinkedIn" again.');
        }
        try {
            (new LinkedinOfficialApi($this->settings()))->connect((string) $request->input('code'), route('linkedin-oauth.callback'));
        } catch (\RuntimeException $e) {
            return redirect()->route('linkedin-settings.index')->with('error', $e->getMessage());
        }

        return redirect()->route('linkedin-settings.index')->with('success', 'LinkedIn is connected for posting.');
    }

    public function disconnect()
    {
        (new LinkedinOfficialApi($this->settings()))->disconnect();

        return $this->json(null, 'Disconnected. Scheduled posts wait until you connect again.');
    }

    // ------------------------------------------------------------------

    /** The extension as a .zip, with this server's address filled in. */
    public function download()
    {
        try {
            $path = LinkedinExtension::zip(url('/'));
        } catch (\RuntimeException $e) {
            return redirect()->route('linkedin-settings.index')->with('error', $e->getMessage());
        }

        return response()->download($path, 'ds-axis-linkedin-assistant-' . LinkedinExtension::version() . '.zip')->deleteFileAfterSend(true);
    }
}
