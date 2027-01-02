<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioSetting;
use App\Models\StudioTheme;
use App\Services\Studio\Platforms\StudioPlatform;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\StudioStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Studio > Settings: each company and its connected social accounts, the
 * platforms' developer apps (one per platform signs in every brand), the AI
 * keys, and the text themes. Sign-in is OAuth: one callback address for all
 * platforms, the platform and brand kept with the state in the session.
 */
class StudioSettingsController extends StudioBaseController
{
    /** Apps whose sign-in brings several accounts (Pages, boards): the admin ticks the company's own. */
    public const PICK_APPS = ['meta', 'linkedin_pages', 'pinterest'];

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        // (2026-12-31) every admin has a personal account of their own, to connect their own profiles on
        $personal = StudioBrand::personalFor($this->uid(), true);
        if ($personal && ($personal->wasRecentlyCreated || $personal->wasChanged('delete_status'))) {
            StudioPlatforms::shareTo($personal); // their LinkedIn, if they connected it on a company already
        }
        $apps = [];
        foreach (StudioPlatforms::offeredApps() as $key => $app) {
            $apps[$key] = $app + [
                'id' => StudioSetting::get('app.' . $key . '.id'),
                'secret' => StudioSetting::masked('app.' . $key . '.secret'),
                'configured' => StudioSetting::has('app.' . $key . '.id') && StudioSetting::has('app.' . $key . '.secret'),
            ];
        }
        $pick = null;
        if ($request->session()->has('studio_meta_pick')) {
            try {
                $pick = Crypt::decrypt($request->session()->get('studio_meta_pick'));
            } catch (\Throwable $e) {
                $request->session()->forget('studio_meta_pick');
            }
        }

        return view('studio.settings', [
            // (2026-12-31) each company with the admin's own LinkedIn copy only (StudioAccount::usableBy)
            'brands' => StudioBrand::active()->visibleTo($this->uid())->ordered()->with(['accounts' => fn ($q) => $q->usableBy($this->uid()), 'theme'])->get(),
            'themes' => $this->themes(),
            'apps' => $apps,
            'platforms' => StudioPlatforms::offered(),
            'redirect' => route('studio-oauth.callback'),
            'ai' => [
                'openai' => StudioSetting::masked('ai.openai.key'),
                'gemini' => StudioSetting::masked('ai.gemini.key'),
                'claude' => StudioSetting::masked('ai.claude.key'),
                'textProvider' => StudioSetting::get('ai.text.provider', 'claude'),
                'textModel' => StudioSetting::get('ai.text.model'),
                'openaiImageModel' => StudioSetting::get('ai.openai.imageModel'),
                'geminiImageModel' => StudioSetting::get('ai.gemini.imageModel'),
                'geminiVideoModel' => StudioSetting::get('ai.gemini.videoModel'),
            ],
            'versions' => ['meta' => StudioSetting::get('app.meta.version'), 'linkedin' => StudioSetting::get('app.linkedin.version')],
            'metaConfigId' => StudioSetting::get('app.meta.configId'),
            'stats' => ['meta' => (bool) StudioSetting::get('app.meta.insights'), 'tiktok' => (bool) StudioSetting::get('app.tiktok.stats')],
            'pinterestSandbox' => (bool) StudioSetting::get('app.pinterest.sandbox'),
            'share' => \App\Services\Studio\StudioProfileShares::installed() ? \App\Models\StudioShareSetting::for($this->uid()) : null,
            'shareVersion' => \App\Services\Studio\StudioShareExtension::version(),
            'fonts' => config('studio.fonts'),
            'pick' => $pick,
            'themeData' => $this->themes()->map->toEditor()->values(),
        ]);
    }

    /** section=apps | ai. A secret left blank keeps the saved one; "clear" removes it. */
    public function save(Request $request)
    {
        $section = (string) $request->input('section');
        $uid = $this->uid();
        // 2027-01-02: the platform apps and the AI keys are every admin's: a sub account cannot change them
        if (in_array($section, ['apps', 'ai'], true) && \App\Support\ModuleAccess::sharedSettingsLocked($uid)) {
            return $this->fail('The platform apps and the AI keys are set by an admin.', 403);
        }
        if ($section === 'apps') {
            $app = (string) $request->input('app');
            if (! array_key_exists($app, StudioPlatforms::offeredApps())) {
                return $this->fail('Unknown platform app.');
            }
            $v = Validator::make($request->all(), ['clientId' => 'nullable|string|max:255', 'clientSecret' => 'nullable|string|max:500', 'version' => 'nullable|string|max:12',
                'configId' => ['nullable', 'regex:/^\s*\d{5,30}\s*$/']], ['configId.regex' => 'The configuration ID is only numbers (Facebook Login for Business > Configurations).']);
            if ($v->fails()) {
                return $this->fail($v->errors()->first());
            }
            if ($app === 'meta' && $request->has('configId')) {
                StudioSetting::put('app.meta.configId', trim((string) $request->input('configId')), false, $uid);
            }
            StudioSetting::put('app.' . $app . '.id', trim((string) $request->input('clientId')), false, $uid);
            if ($request->boolean('clear')) {
                StudioSetting::put('app.' . $app . '.secret', null, true, $uid);
            } elseif (trim((string) $request->input('clientSecret')) !== '') {
                StudioSetting::put('app.' . $app . '.secret', trim((string) $request->input('clientSecret')), true, $uid);
            }
            if (in_array($app, ['meta', 'linkedin'], true) && $request->has('version')) {
                $version = trim((string) $request->input('version'));
                if ($version !== '' && ! preg_match($app === 'meta' ? '/^v\d{2}\.0$/' : '/^20\d{2}(0[1-9]|1[01])$/', $version)) {
                    return $this->fail($app === 'meta' ? 'The Graph API version looks like v27.0.' : 'The LinkedIn API version is a month, like 202611 (LinkedIn makes none in December).');
                }
                StudioSetting::put('app.' . $app . '.version', $version, false, $uid);
            }
            // 2026-12-09: a Pinterest app with Trial access writes to Pinterest's sandbox
            if ($app === 'pinterest' && $request->has('sandboxField')) {
                StudioSetting::put('app.pinterest.sandbox', $request->boolean('sandbox') ? '1' : null, false, $uid);
            }
            // Post results: Meta's views and reach (read_insights, instagram_manage_insights), TikTok's counts (video.list)
            $statsKey = ['meta' => 'app.meta.insights', 'tiktok' => 'app.tiktok.stats'][$app] ?? null;
            if ($statsKey && $request->has('statsField')) {
                $was = (bool) StudioSetting::get($statsKey);
                StudioSetting::put($statsKey, $request->boolean('stats') ? '1' : null, false, $uid);
                if (! $was && $request->boolean('stats')) {
                    return $this->ok(null, config('studio.apps.' . $app . '.label') . ' app saved. Now press Connect again on each company\'s ' . ($app === 'meta' ? 'Facebook + Instagram' : 'TikTok') . ' so the new permission is given.');
                }
            }

            return $this->ok(null, config('studio.apps.' . $app . '.label') . ' app saved. Now press Connect on each company (above) to sign in its accounts.');
        }
        if ($section === 'ai') {
            $v = Validator::make($request->all(), [
                'textProvider' => 'nullable|in:claude,openai,gemini',
                'textModel' => 'nullable|string|max:80',
                'openaiImageModel' => 'nullable|string|max:80',
                'geminiImageModel' => 'nullable|string|max:80',
                'geminiVideoModel' => 'nullable|string|max:80',
            ]);
            if ($v->fails()) {
                return $this->fail($v->errors()->first());
            }
            foreach (['openai', 'gemini', 'claude'] as $p) {
                if ($request->boolean('clear_' . $p)) {
                    StudioSetting::put('ai.' . $p . '.key', null, true, $uid);
                } elseif (trim((string) $request->input($p . 'Key')) !== '') {
                    StudioSetting::put('ai.' . $p . '.key', trim((string) $request->input($p . 'Key')), true, $uid);
                }
            }
            StudioSetting::put('ai.text.provider', $request->input('textProvider'), false, $uid);
            foreach (['textModel' => 'ai.text.model', 'openaiImageModel' => 'ai.openai.imageModel', 'geminiImageModel' => 'ai.gemini.imageModel', 'geminiVideoModel' => 'ai.gemini.videoModel'] as $field => $key) {
                $value = trim((string) $request->input($field));
                if ($value !== '' && ! preg_match('/^[A-Za-z0-9._:\-\/]+$/', $value)) {
                    return $this->fail('A model name has only letters, numbers, dots and dashes.');
                }
                StudioSetting::put($key, $value, false, $uid);
            }

            return $this->ok(null, 'AI settings saved.');
        }

        return $this->fail('Unknown section.');
    }

    /** action=save (with or without id) | delete. Multipart (logo). */
    public function brand(Request $request)
    {
        $brand = $request->filled('id') ? StudioBrand::active()->visibleTo($this->uid())->find((int) $request->input('id')) : null;
        if ($request->filled('id') && ! $brand) {
            return $this->fail('Company not found.', 404);
        }
        // 2027-01-02: companies are every admin's: a sub account may change its own company's details, never add or remove one
        if (\App\Support\ModuleAccess::sharedSettingsLocked($this->uid()) && (! $brand || $request->input('action') === 'delete')) {
            return $this->fail('Only an admin adds or removes companies.', 403);
        }
        if ($request->input('action') === 'delete') {
            if (! $brand) {
                return $this->fail('Company not found.', 404);
            }
            if ($brand->isPersonal()) {
                return $this->fail('Your personal account stays: disconnect its accounts instead, or untick the platforms it posts to.');
            }
            $brand->update(['delete_status' => 'deleted']);
            StudioAccount::active()->where('brandId', $brand->id)->update(['delete_status' => 'deleted', 'accessToken' => null, 'refreshToken' => null]);

            return $this->ok(null, $brand->name . ' removed, with its connected accounts.');
        }
        $v = Validator::make($request->all(), [
            'name' => 'required|string|max:80',
            'website' => 'nullable|url|max:255',
            'themeId' => 'nullable|integer',
            'description' => 'nullable|string|max:1500',
            'defaultHashtags' => 'nullable|string|max:500',
            'logo' => 'nullable|image|mimes:jpeg,png,webp|max:2048',
            'platforms' => 'nullable|array',
            'platforms.*' => 'string|in:' . implode(',', array_keys(StudioPlatforms::offered())),
        ], [
            'name.required' => 'Give the company a name.',
            'platforms.*.in' => 'That platform is not offered.',
            'logo.max' => 'The logo can be 2 MB at most.',
            'logo.image' => 'The logo must be a PNG, JPG or WebP picture.',
            'logo.mimes' => 'The logo must be a PNG, JPG or WebP picture.',
            'logo.uploaded' => 'The logo did not arrive. Try a smaller file.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $fields = [
            'name' => trim((string) $request->input('name')),
            'website' => $request->input('website') ?: null,
            'themeId' => $request->filled('themeId') && StudioTheme::active()->whereKey((int) $request->input('themeId'))->exists() ? (int) $request->input('themeId') : null,
            'description' => $request->input('description'),
            'defaultHashtags' => $request->input('defaultHashtags'),
        ];
        // 2026-12-09: which platforms the company posts to (the form always sends platformsField)
        if ($request->has('platformsField')) {
            $chosen = array_values(array_intersect(array_keys(StudioPlatforms::offered()), (array) $request->input('platforms', [])));
            if (! $chosen) {
                return $this->fail('Tick at least one platform the company posts to.');
            }
            $fields['platforms'] = $chosen;
        }
        $oldLogo = $brand ? $brand->logoPath : null;
        if ($request->hasFile('logo')) {
            $fields['logoPath'] = $this->storeImage($request->file('logo'), 'brands');
        } elseif ($request->boolean('removeLogo')) {
            $fields['logoPath'] = null;
        }
        if ($brand) {
            $brand->update($fields);
            // the replaced or removed upload (never a picture that ships with the app)
            if (array_key_exists('logoPath', $fields) && $oldLogo && $oldLogo !== $fields['logoPath'] && str_starts_with($oldLogo, 'studio/')) {
                StudioStorage::delete($oldLogo);
            }
        } else {
            $key = Str::slug($fields['name'], '') ?: 'brand';
            $base = $key;
            for ($i = 2; StudioBrand::where('brandKey', $key)->exists(); $i++) {
                $key = $base . $i;
            }
            $brand = StudioBrand::create($fields + ['brandKey' => mb_substr($key, 0, 40), 'usersId' => $this->uid(), 'sortOrder' => (int) StudioBrand::max('sortOrder') + 1, 'delete_status' => 'active']);
        }
        StudioPlatforms::shareTo($brand->fresh()); // ticked LinkedIn: your profile, if it is connected on another company

        return $this->ok(['id' => $brand->id], $brand->name . ' saved.');
    }

    /** action=save (with or without id) | delete. Multipart (logo). */
    public function theme(Request $request)
    {
        $theme = $request->filled('id') ? StudioTheme::active()->find((int) $request->input('id')) : null;
        if ($request->filled('id') && ! $theme) {
            return $this->fail('Theme not found.', 404);
        }
        if ($request->input('action') === 'delete') {
            if (! $theme) {
                return $this->fail('Theme not found.', 404);
            }
            if (\App\Support\ModuleAccess::sharedSettingsLocked($this->uid())) {
                return $this->fail('Only an admin removes themes.', 403);
            }
            if (StudioTheme::active()->count() <= 1) {
                return $this->fail('Keep at least one theme.');
            }
            $theme->update(['delete_status' => 'deleted']);
            StudioBrand::where('themeId', $theme->id)->update(['themeId' => null]);

            return $this->ok(null, 'Theme removed.');
        }
        $fonts = (array) config('studio.fonts');
        $v = Validator::make($request->all(), [
            'name' => 'required|string|max:80',
            'colors' => 'required|array',
            'colors.*' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'headingFont' => 'required|in:' . implode(',', $fonts),
            'bodyFont' => 'required|in:' . implode(',', $fonts),
            'triviaLabel' => 'nullable|string|max:40',
            'radius' => 'nullable|integer|min:0|max:80',
            'emoji' => 'nullable|string|max:16',
            'cardOpacity' => 'nullable|numeric|min:0.3|max:1',
            'card' => 'nullable|in:classic,glass,pop,pro,arcade,facets',
            'logo' => 'nullable|image|mimes:jpeg,png,webp|max:2048',
        ], ['colors.*.regex' => 'Colours are written like #15803d.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $colors = [];
        foreach (array_keys(StudioTheme::COLOR_KEYS) as $k) {
            $colors[$k] = strtolower((string) ($request->input('colors.' . $k) ?: '#ffffff'));
        }
        $fields = [
            'name' => trim((string) $request->input('name')),
            'colors' => $colors,
            'headingFont' => $request->input('headingFont'),
            'bodyFont' => $request->input('bodyFont'),
            'triviaLabel' => (string) $request->input('triviaLabel', ''),
            'radius' => (int) $request->input('radius', 24),
            // the long logos (set by migration, e.g. anee.io's) are not on this form: they stay
            'style' => array_intersect_key((array) optional($theme)->style, array_flip(['longLogo', 'longLogoOnLight'])) + [
                // the trivia card: 'classic' (light card, label pill), 'glass' (dark tinted, as on
                // anee.io), 'pop' (white card on a ledge, as on dragonscalegames.digital), 'pro'
                // (clean white card with a progress line), 'arcade' (bold outlined sticker with a
                // ribbon label, as in Salpakan Tactics!) or 'facets' (deep navy with bright faceted
                // triangles, John Tugare's look since 2026-12-24; also the Post designer's look)
                'card' => in_array($request->input('card'), ['glass', 'pop', 'pro', 'arcade', 'facets'], true) ? $request->input('card') : 'classic',
                'emoji' => (string) $request->input('emoji', ''),
                'shadow' => $request->boolean('shadow'),
                'glow' => $request->boolean('glow'),
                'showLogo' => $request->boolean('showLogo'),
                'cardOpacity' => (float) $request->input('cardOpacity', 0.96),
            ],
        ];
        if ($request->hasFile('logo')) {
            $fields['logoPath'] = $this->storeImage($request->file('logo'), 'themes');
        }
        if ($theme) {
            $theme->update($fields);
        } else {
            $key = Str::slug($fields['name'], '') ?: 'theme';
            $base = $key;
            for ($i = 2; StudioTheme::where('themeKey', $key)->exists(); $i++) {
                $key = $base . $i;
            }
            $theme = StudioTheme::create($fields + ['themeKey' => mb_substr($key, 0, 40), 'usersId' => $this->uid(), 'sortOrder' => (int) StudioTheme::max('sortOrder') + 1, 'delete_status' => 'active']);
        }

        return $this->ok(['id' => $theme->id, 'theme' => $theme->fresh()->toEditor()], 'Theme saved.');
    }

    /**
     * action=disconnect (id) | add (brand, platform fbprofile|reddit|tiktok, ...): accounts the
     * Sharer extension posts to have no sign-in; they are added here (2026-12-09; TikTok 2026-12-26).
     */
    public function account(Request $request)
    {
        if ($request->input('action') === 'add') {
            $brand = StudioBrand::active()->visibleTo($this->uid())->find((int) $request->input('brand'));
            $platform = (string) $request->input('platform');
            // TikTok (2026-12-26): its API stays for accounts signed in with it; one added here is posted by the extension
            if (! $brand || ! (StudioPlatforms::viaExtension($platform) || $platform === 'tiktok') || StudioPlatforms::isOff($platform)) {
                return $this->fail('Pick a company and a platform the extension posts to.');
            }
            if (! $brand->usesPlatform($platform)) {
                return $this->fail($brand->name . ' does not post to ' . (config('studio.platforms.' . $platform . '.label') ?: $platform) . ' yet: tick it under the company (change) first.');
            }
            try {
                $account = \App\Services\Studio\StudioExtensionPosts::addAccount($brand, $platform, $request->only(['subreddit', 'username', 'postAs', 'gapDays', 'flair', 'notes', 'groupUrl', 'groupName']), $this->uid());
            } catch (\InvalidArgumentException $e) {
                return $this->fail($e->getMessage());
            }

            return $this->ok(['id' => $account->id], $account->platformInfo()['label'] . ' ' . $account->displayName() . ' added to ' . $brand->name . '.');
        }
        $account = StudioAccount::active()->with('brand')->find((int) $request->input('id'));
        // (2026-12-31) another admin's personal account is theirs alone, and so is their LinkedIn on the companies
        if (! $account || ($account->brand && ! $account->brand->visibleTo($this->uid())) || ! $account->usableBy($this->uid())) {
            return $this->fail('Account not found.', 404);
        }
        if ($request->input('action') === 'disconnect') {
            // the LinkedIn profile is one sign-in for every company: it goes from all of them
            // (2026-12-31: this admin's own copies; the other admins' LinkedIn stay)
            $rows = StudioPlatforms::oneForAll((string) $account->platform)
                ? StudioAccount::active()->where('platform', $account->platform)->where('externalId', $account->externalId)->where('usersId', $account->usersId)->get()
                : collect([$account]);
            if (! $rows->contains('id', $account->id)) {
                $rows->push($account);
            }
            foreach ($rows as $row) {
                $row->forceFill(['delete_status' => 'deleted', 'accessToken' => null, 'refreshToken' => null, 'status' => 'expired'])->save();
            }

            return $this->ok(null, $account->platformInfo()['label'] . ' ' . $account->displayName() . ' disconnected' . ($rows->count() > 1 ? ' from every company' : '')
                . '. Scheduled posts to it will fail until it is connected again.');
        }

        return $this->fail('Unknown action.');
    }

    // ------------------------------------------------------------------
    // Sign-in with the platforms
    // ------------------------------------------------------------------

    /** ?app=meta|google|tiktok|linkedin|x&brand= */
    public function oauthStart(Request $request)
    {
        $appKey = (string) $request->query('app');
        $brand = StudioBrand::active()->visibleTo($this->uid())->find((int) $request->query('brand'));
        if (! $brand || ! array_key_exists($appKey, StudioPlatforms::offeredApps())) {
            return redirect()->route('studio-settings.index')->with('error', 'Pick a company and a platform to connect.');
        }
        $platform = StudioPlatforms::forApp($appKey);
        if (! $platform->configured()) {
            return redirect()->to(route('studio-settings.index') . '#apps')->with('error', 'Save the ' . config('studio.apps.' . $appKey . '.label') . ' app\'s ' . config('studio.apps.' . $appKey . '.idLabel') . ' and secret first (Platform apps, below).');
        }
        try {
            $platform->checkApp();
        } catch (\Throwable $e) {
            return redirect()->to(route('studio-settings.index') . '#apps')->with('error', \App\Services\Studio\StudioErrors::say($e, 'The ' . config('studio.apps.' . $appKey . '.label') . ' app could not be checked (the error is in the server log). Press Connect again.'));
        }
        // Instagram (no Page): ?fresh=1 signs in another account (asks for the password)
        if ($request->boolean('fresh') && $platform instanceof \App\Services\Studio\Platforms\InstagramLoginPlatform) {
            $platform->freshLogin();
        }
        $state = Str::random(40);
        $verifier = $platform->usesPkce() ? StudioPlatform::pkceVerifier() : null;
        $request->session()->put('studio_oauth', ['state' => $state, 'app' => $appKey, 'brand' => $brand->id, 'verifier' => $verifier, 'at' => time()]);

        return redirect()->away($platform->authorizeUrl($state, route('studio-oauth.callback'), $verifier ? StudioPlatform::pkceChallenge($verifier) : null));
    }

    public function oauthCallback(Request $request)
    {
        $saved = (array) $request->session()->pull('studio_oauth', []);
        $back = redirect()->route('studio-settings.index');
        if ($request->filled('error')) {
            return $back->with('error', 'The platform said: ' . Str::limit((string) ($request->input('error_description') ?: $request->input('error_message') ?: $request->input('error')), 240));
        }
        if (empty($saved['state']) || ! hash_equals((string) $saved['state'], (string) $request->input('state')) || time() - (int) ($saved['at'] ?? 0) > 1800) {
            return $back->with('error', 'The sign-in could not be matched to this page (or took too long). Press Connect again.');
        }
        $brand = StudioBrand::active()->visibleTo($this->uid())->find((int) $saved['brand']);
        if (! $brand) {
            return $back->with('error', 'That company was removed meanwhile.');
        }
        try {
            $candidates = StudioPlatforms::forApp($saved['app'])->connect((string) $request->input('code'), route('studio-oauth.callback'), $saved['verifier'] ?? null);
        } catch (\Throwable $e) {
            return $back->with('error', \App\Services\Studio\StudioErrors::say($e, 'The sign-in could not be finished (the error is in the server log). Press Connect again.'));
        }
        if (! $candidates) {
            return $back->with('error', $saved['app'] === 'meta'
                ? 'Facebook gave no Pages. Sign in with the Facebook account that manages ' . $brand->name . '\'s Page, and tick that Page (and its Instagram) when Facebook asks.'
                : 'The platform did not say which account signed in. Try again.');
        }
        if (in_array($saved['app'], self::PICK_APPS, true)) {
            // Several Pages / boards may come back: the admin picks the brand's own.
            $request->session()->put('studio_meta_pick', Crypt::encrypt(['brand' => $brand->id, 'brandName' => $brand->name, 'app' => $saved['app'], 'candidates' => array_values($candidates)]));

            return redirect()->to(route('studio-settings.index') . '#pick');
        }
        $names = [];
        $shared = false;
        foreach ($candidates as $c) {
            $account = StudioPlatforms::saveAccount($brand, $c, $this->uid());
            $names[] = $account->platformInfo()['label'] . ' ' . $account->displayName();
            $shared = $shared || StudioPlatforms::oneForAll((string) $account->platform);
        }

        return $back->with('success', implode(', ', $names) . ' connected to ' . $brand->name
            . ($shared ? ', and to every other company that posts to LinkedIn: your own profile, for the posts you make (each admin connects their own).' : '.'));
    }

    /** The Pages / Instagram accounts the admin ticked after signing in with Facebook: picks[] = candidate index. */
    public function oauthPick(Request $request)
    {
        $back = redirect()->route('studio-settings.index');
        if (! $request->session()->has('studio_meta_pick')) {
            return $back->with('error', 'That sign-in has expired. Press Connect again.');
        }
        try {
            $pick = Crypt::decrypt($request->session()->pull('studio_meta_pick'));
        } catch (\Throwable $e) {
            return $back->with('error', 'That sign-in could not be read. Press Connect again.');
        }
        if ($request->input('cancel')) {
            return $back->with('success', 'Nothing was connected.');
        }
        $brand = StudioBrand::active()->visibleTo($this->uid())->find((int) $pick['brand']);
        if (! $brand) {
            return $back->with('error', 'That company was removed meanwhile.');
        }
        $names = [];
        $saved = null;
        foreach ((array) $request->input('picks', []) as $i) {
            $c = $pick['candidates'][(int) $i] ?? null;
            if ($c) {
                $saved = $account = StudioPlatforms::saveAccount($brand, $c, $this->uid());
                $names[] = $account->platformInfo()['label'] . ' ' . $account->displayName();
            }
        }
        // Pinterest: every board of one Pinterest user shares one sign-in, so boards ticked before get the new one too
        if ($saved && $saved->platform === 'pinterest') {
            try {
                (new \App\Services\Studio\Platforms\PinterestPlatform())->shareTokens($saved);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $names
            ? $back->with('success', implode(', ', $names) . ' connected to ' . $brand->name . '.')
            : $back->with('error', 'Nothing was ticked, so nothing was connected.');
    }

    private function storeImage($file, string $folder): string
    {
        $ext = strtolower($file->guessExtension() ?: 'png');
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        $path = StudioStorage::newPath($this->uid(), $ext, $folder);
        StudioStorage::putBytes($path, (string) file_get_contents($file->getRealPath()), $file->getMimeType());

        return $path;
    }
}
