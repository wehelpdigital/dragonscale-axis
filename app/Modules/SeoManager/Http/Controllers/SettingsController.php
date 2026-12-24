<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\Google;
use App\Modules\SeoManager\Services\PageSpeed;
use App\Modules\SeoManager\Services\Plans\PlanChecks;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Services\SeoAi;
use App\Modules\SeoManager\Services\SiteTags\SiteTagError;
use App\Modules\SeoManager\Services\SiteTags\SiteTags;
use App\Modules\SeoManager\Services\UbConnect;
use App\Modules\SeoManager\Services\UbResearch;
use App\Modules\SeoManager\Support\GoogleAuth;
use App\Modules\SeoManager\Support\SeoExtension;
use App\Modules\SeoManager\Support\UbError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Validator;

/**
 * SEO Manager > Settings: the Google service account (one key for every site's Search
 * Console and GA4), the Ubersuggest connection, the Claude key and model, the checks' options,
 * what each website carries in its pages (analytics tags, pixels, search engines' codes) and the SEO Helper extension. Keys are kept encrypted and never sent back to the page.
 */
class SettingsController extends SeoController
{
    public function index()
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }
        $s = SeoSetting::for($this->uid());

        $tagSites = SeoSite::active()->forUser($this->uid())->orderBy('id')->get()
            ->map(fn ($x) => ['id' => $x->id, 'name' => $x->name, 'can' => SiteTags::for($x) !== null])->values();

        return view('seo::settings', ['state' => $this->state($s), 'app' => DesktopApp::ready() ? DesktopAppController::state($s) : null, 'tagSites' => $tagSites]);
    }

    private function state(SeoSetting $s): array
    {
        [$creds, $source] = GoogleAuth::credentials($s);
        $ai = new SeoAi($s);

        return [
            'google' => [
                'own' => (bool) $s->google(),
                'email' => $creds['client_email'] ?? null,
                'source' => $source,   // seo | touristguideph | null
            ],
            'ai' => [
                'own' => (bool) $s->aiKey(),
                'ready' => $ai->ready(),
                'source' => $ai->source(),
                'model' => $s->model(),
                'effort' => $s->effort(),
                'models' => SeoSetting::MODELS,
                'efforts' => SeoSetting::EFFORTS,
            ],
            'options' => [
                'dailyAnalyze' => (bool) $s->dailyAnalyze,
                'crawlLimit' => (int) ($s->crawlLimit ?: 30),
                'autoResearch' => (bool) $s->autoResearch,
                'researchDays' => $s->researchEvery(),
                'autoApprove' => \App\Modules\SeoManager\Services\AutoApprove::ready() ? (bool) $s->autoApprove : false,
            ],
            'ub' => $s->ubStatus(),
            'speed' => PageSpeed::state($s),
            'ext' => $s->extStatus() + ['latest' => SeoExtension::version(), 'serverUrl' => url('/')],
        ];
    }

    public function saveGoogle(Request $request)
    {
        $raw = $request->hasFile('file') ? (string) file_get_contents($request->file('file')->getRealPath()) : (string) $request->input('json');
        if (strlen($raw) > 20000) {
            return $this->fail('That is too big for a service account key.');
        }
        $json = GoogleAuth::parse($raw);
        if (!$json) {
            return $this->fail('That is not a Google service account key. In Google Cloud > IAM > Service accounts > your account > Keys > Add key > JSON, download it and paste the whole file here.');
        }
        $s = SeoSetting::for($this->uid());
        $s->setGoogle($json);
        $s->save();

        return $this->ok('Saved. Now add ' . $json['client_email'] . ' to each site\'s Search Console and GA4.', $this->state($s));
    }

    public function removeGoogle()
    {
        $s = SeoSetting::for($this->uid());
        $s->setGoogle(null);
        $s->save();

        return $this->ok('Removed.', $this->state($s));
    }

    /** Can the key sign in, and which Search Console properties can it read? */
    public function testGoogle()
    {
        $google = Google::for(SeoSetting::for($this->uid()));
        if (!$google) {
            return $this->fail('Save a service account key first.');
        }
        try {
            $sites = $google->gscSites();
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }

        return $this->ok($sites
            ? 'The key works. Search Console properties it can read: ' . implode(', ', array_keys($sites)) . '.'
            : 'The key works, but no Search Console property has added ' . $google->email() . ' yet.', ['properties' => array_keys($sites), 'email' => $google->email()]);
    }

    public function saveAi(Request $request)
    {
        $v = Validator::make($request->all(), [
            'key' => 'nullable|string|max:300',
            'model' => ['required', Rule::in(SeoSetting::MODELS)],
            'effort' => ['required', Rule::in(SeoSetting::EFFORTS)],
        ], ['model.in' => 'Pick one of the models listed.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $s = SeoSetting::for($this->uid());
        $key = trim((string) $request->key);
        if ($request->boolean('clear')) {
            $s->setAiKey(null);
        } elseif ($key !== '') {
            if (!preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,}$/', $key)) {
                return $this->fail('That does not look like a Claude API key (it starts with sk-ant-).');
            }
            $s->setAiKey($key);
        }
        $s->aiModel = $request->model;
        $s->aiEffort = $request->effort;
        $s->save();

        return $this->ok('Saved.', $this->state($s));
    }

    public function testAi()
    {
        $ai = new SeoAi(SeoSetting::for($this->uid()));
        if (!$ai->ready()) {
            return $this->fail('No Claude key: add one above.');
        }
        try {
            $ai->test();
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }

        return $this->ok('Claude answered (' . $ai->model() . ', key from ' . $ai->source() . ').');
    }

    public function saveOptions(Request $request)
    {
        $v = Validator::make($request->all(), ['crawlLimit' => 'required|integer|min:5|max:200', 'researchDays' => 'nullable|integer|min:3|max:60'], [
            'crawlLimit.*' => 'Pages to read: a number from 5 to 200.',
            'researchDays.*' => 'Research every: a number of days from 3 to 60.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $s = SeoSetting::for($this->uid());
        $s->update([
            'dailyAnalyze' => $request->boolean('dailyAnalyze'),
            'crawlLimit' => (int) $request->crawlLimit,
            'autoResearch' => $request->boolean('autoResearch'),
            'researchDays' => $request->filled('researchDays') ? (int) $request->researchDays : $s->researchEvery(),
        ] + (\App\Modules\SeoManager\Services\AutoApprove::ready() && $request->has('autoApprove') ? ['autoApprove' => $request->boolean('autoApprove')] : []));

        return $this->ok('Saved.', $this->state($s));
    }

    /**
     * Speed on phones (PageSpeed Insights). test=1 tries what is saved: the key, else the Google service
     * account, which needs no key, only the API turned on in its project. key = a new key, tried on one
     * of the admin's websites before it is kept; clear=1 removes it.
     */
    public function savePsi(Request $request)
    {
        $s = SeoSetting::for($this->uid());
        if ($request->boolean('clear')) {
            $s->setPsiKey(null);
            $s->save();

            PageSpeed::forget($this->uid());

            return $this->ok('The key is removed.', $this->state($s));
        }
        if ($request->boolean('look')) {   // the page asks how the test in the background went
            return $this->ok('', $this->state($s));
        }
        $test = $request->boolean('test');
        $key = $test ? (string) $s->psiKey() : trim((string) $request->input('key'));
        if (!$test && !preg_match('/^[0-9A-Za-z_\-.]{30,200}$/', $key)) {
            return $this->fail('That does not look like a Google API key: most start with AIza and have 39 letters and numbers. The steps are above the box.');
        }
        $psi = $test ? PageSpeed::for($s) : new PageSpeed($key, GoogleAuth::credentials($s)[0]);
        if (!$psi) {
            return $this->fail('Save the Google service account key (Google, above) first, or paste an API key.');
        }
        $site = SeoSite::active()->forUser($this->uid())->orderBy('id')->get()->first(fn ($x) => PlanChecks::isPublic($x->url));
        @set_time_limit(90);
        $url = $site ? $site->url : 'https://example.com/';
        $t = $psi->check($url);
        $refused = collect($t['tries'])->firstWhere('way', 'key');
        $keep = !$test && (!$refused || (!$t['ok'] && !in_array($refused['kind'], ['key', 'type'], true)));
        if ($keep) {
            $s->setPsiKey($key);
            $s->save();
        }
        if ($t['ok'] || $test || $keep) {
            PageSpeed::remember($this->uid(), $t);
        }
        if (!$t['ok']) {
            return $keep || $test ? $this->ok(($test ? '' : 'The key is saved, but it does not work yet. ') . $t['message'], $this->state($s) + ['works' => false])
                : $this->fail($refused['message'] . ' It is not saved.' . ($refused['said'] ? ' Google said: ' . $refused['said'] : ''), 422, $this->state($s));
        }
        if (!empty($t['pending'])) {
            $this->later([PageSpeed::class, 'finish'], $this->uid(), $url);
        }
        $done = Plans::speedIsOn($this->uid(), Auth::user()->name ?? 'you');

        return $this->ok(($refused && !$test ? 'Google refuses this key, but it works without one, through your Google service account. The key is not saved. ' : '') . $t['message']
            . ' Every check and analysis now tests the home page and the busiest pages of each website.' . ($done ? ' It is marked done in the Action plan.' : ''), $this->state($s) + ['works' => true]);
    }

    // ------------------------------------------------------------------ analytics and search verification (Services\SiteTags)

    /** One website's boxes, and what reads its Search Console and GA4 here. */
    public function tags(Request $request)
    {
        $site = $this->site((int) $request->query('site'));
        if (!$site) {
            return $this->fail('Pick a website.');
        }

        return $this->ok('', $this->tagState($site));
    }

    private function tagState(SeoSite $site): array
    {
        $state = [
            'site' => $site->id, 'name' => $site->name, 'url' => $site->url,
            'reports' => ['ga4' => $site->ga4PropertyId, 'gaStatus' => $site->gaStatus, 'gaError' => $site->gaError,
                'gsc' => $site->gscProperty, 'gscStatus' => $site->gscStatus, 'gscError' => $site->gscError],
        ];
        $store = SiteTags::for($site);
        if (!$store) {
            return $state + ['none' => 'SEO Manager cannot set what this website carries yet: only anee.io and TouristGuide.ph.'];
        }
        if ($why = $store->unavailable()) {
            return $state + ['none' => $why];
        }

        return $state + ['groups' => $store->groups(), 'about' => $store->about()];
    }

    public function saveTags(Request $request)
    {
        $site = $this->site((int) $request->input('site'));
        $store = $site ? SiteTags::for($site) : null;
        if (!$store || $store->unavailable()) {
            return $this->fail($site ? 'This website\'s settings cannot be changed from here.' : 'Pick a website.');
        }
        try {
            $notes = $store->save((array) $request->input('values', []));
        } catch (SiteTagError $e) {
            return $this->fail($e->getMessage());
        }

        return $this->ok(trim('Saved. ' . implode(' ', $notes)), $this->tagState($site));
    }

    /** Reads the live home page: is what is set here on it? */
    public function checkTags(Request $request)
    {
        $site = $this->site((int) $request->input('site'));
        $store = $site ? SiteTags::for($site) : null;
        if (!$store || $store->unavailable()) {
            return $this->fail($site ? 'This website\'s settings cannot be checked from here.' : 'Pick a website.');
        }
        @set_time_limit(60);

        return $this->ok('', SiteTags::check($site, $store));
    }

    // ------------------------------------------------------------------ the Ubersuggest connection

    /** Off to Ubersuggest's own sign-in page; it comes back to ubCallback(). */
    public function ubConnect(Request $request)
    {
        try {
            $begun = UbConnect::begin(route('seo.ubersuggest.callback'));
        } catch (UbError $e) {
            return $this->ubBack('error', $e->getMessage());
        }
        $request->session()->put('seo_ub_connect', ['uid' => $this->uid(), 'at' => time()] + $begun);

        return redirect()->away($begun['url']);
    }

    /** Ubersuggest sends the admin back here with a code (or with why not). */
    public function ubCallback(Request $request)
    {
        $begun = $request->session()->pull('seo_ub_connect');
        if (!is_array($begun) || $begun['uid'] !== $this->uid() || $begun['at'] < time() - 3600
            || !is_string($request->query('state')) || !hash_equals($begun['state'], $request->query('state'))) {
            return $this->ubBack('error', 'That sign-in is too old or was started somewhere else. Press Connect Ubersuggest again.');
        }
        $code = $request->query('code');
        if (!is_string($code) || $code === '') {
            return $this->ubBack('error', $request->query('error') === 'access_denied'
                ? 'You did not allow it on Ubersuggest, so nothing was connected.'
                : 'Ubersuggest did not finish the sign-in. Press Connect Ubersuggest to try again.');
        }
        $s = SeoSetting::for($this->uid());
        try {
            (new UbConnect($s))->finish($code, $begun);
        } catch (UbError $e) {
            return $this->ubBack('error', $e->getMessage());
        }
        if (config('seo.run_after_response', true)) {
            $uid = $this->uid();
            dispatch(function () use ($uid) {
                @set_time_limit(0);
                @ignore_user_abort(true);
                UbResearch::runFor($uid, true);
            })->afterResponse();
        }

        return $this->ubBack('success', 'Ubersuggest is connected' . ($s->ubEmail ? ' (' . $s->ubEmail . ')' : '') . '. '
            . ($s->autoResearch ? 'The research of your websites starts by itself now: see Ubersuggest research.' : 'Automatic research is off: turn it on below, or press Research now on the Ubersuggest research page.'));
    }

    private function ubBack(string $kind, string $message)
    {
        return redirect()->to(route('seo.settings') . '#ub')->with($kind, $message);
    }

    public function ubDisconnect()
    {
        $s = SeoSetting::for($this->uid());
        (new UbConnect($s))->disconnect();

        return $this->ok('Disconnected. Ubersuggest is no longer asked; what came in stays.', $this->state($s));
    }

    /** Does the connection answer, and how many of today's searches are left? */
    public function ubTest()
    {
        $s = SeoSetting::for($this->uid());
        $ub = new UbConnect($s);
        if (!$ub->connected()) {
            return $this->fail($s->ubError ?: 'Connect Ubersuggest first.', 422, $this->state($s));
        }
        try {
            $r = (array) data_get($ub->call('user_limits'), 'usage.account.reports', []);
        } catch (UbError $e) {
            return $this->fail($e->getMessage(), 422, $this->state($s->refresh()));
        }

        return $this->ok('The connection works.' . (is_numeric($r['used'] ?? null) && is_numeric($r['limit'] ?? null)
            ? ' Searches used today: ' . (int) $r['used'] . ' of ' . (int) $r['limit'] . '.' : ''), $this->state($s));
    }

    /** A new extension key (the old one stops working). Shown once. */
    public function extKey()
    {
        $s = SeoSetting::for($this->uid());
        $token = $s->issueExtToken();

        return $this->ok('New key made. Paste it in the SEO Helper\'s window; the old key no longer works.', ['token' => $token, 'state' => $this->state($s->refresh())]);
    }

    public function extStatus()
    {
        return $this->ok('OK', SeoSetting::for($this->uid())->extStatus() + ['latest' => SeoExtension::version()]);
    }

    public function extDownload()
    {
        try {
            $path = SeoExtension::zip(url('/'));
        } catch (\RuntimeException $e) {
            return redirect()->route('seo.settings')->with('error', $e->getMessage());
        }

        return response()->download($path, SeoExtension::FOLDER_IN_ZIP . '-' . SeoExtension::version() . '.zip')->deleteFileAfterSend(true);
    }
}
