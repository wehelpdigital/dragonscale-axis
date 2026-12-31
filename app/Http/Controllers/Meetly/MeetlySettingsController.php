<?php

namespace App\Http\Controllers\Meetly;

use App\Models\MeetlyPlanReminder;
use App\Services\Meetly\MeetlyApp;
use App\Services\Meetly\MeetlyCallbacks;
use App\Services\Meetly\MeetlyPlanReminders;
use App\Services\Meetly\MeetlySettings;
use App\Services\Payments\PaySettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Meetly > Settings: the plan table (prices, limits, on sale or not), webinar
 * time (on sale, hours and price of a pack, days valid) and the storage packs'
 * prices, which GET /site answers and every checkout is priced from; the
 * support email (how buyers pay, the GCash and bank accounts, the AI receipt
 * check and PayPal, is Settings > Payments since 2026-12-29); and the
 * connection to Meetly (MEETLY_APP_URL, whether MEETLY_API_TOKEN is set, and
 * a Test connection that asks Meetly's /health); and the reminder e-mails
 * before a plan ends (MeetlyPlanReminders: on/off, the days, the sender, the
 * texts, a test send and the latest ones sent); and AI clips in Meetly's
 * video editor (on/off, the Claude model and its budget per cycle of the
 * Claude credits, the day they renew, the Gemini model after it, and what
 * Meetly last reported it spent).
 */
class MeetlySettingsController extends MeetlyController
{
    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Settings');
        }

        return view('meetly.settings', [
            'plans' => MeetlySettings::plans(),
            'hourPack' => MeetlySettings::hourPack(),
            'aiPack' => MeetlySettings::aiPack(),
            'teamPack' => MeetlySettings::teamPack(),
            'storagePacks' => MeetlySettings::storagePacks(),
            'pay' => MeetlySettings::pay(),
            // How buyers pay, as Settings > Payments has it (shared by every business).
            'payOptions' => PaySettings::options(),
            'paySettings' => PaySettings::settings(),
            'appUrl' => (string) config('meetly.app_url', ''),
            'tokenSet' => trim((string) config('meetly.api_token', '')) !== '',
            'lastHealth' => MeetlyApp::lastHealth(),
            'apiBase' => rtrim((string) config('app.url', ''), '/').'/api/meetly/v1',
            'reminders' => MeetlyPlanReminders::settings(),
            'reminderDays' => MeetlyPlanReminders::DAY_CHOICES,
            'reminderFields' => MeetlyPlanReminders::FIELDS,
            'resendKeySet' => MeetlyPlanReminders::key() !== '',
            'recentReminders' => Schema::hasTable('meetly_plan_reminders')
                ? MeetlyPlanReminder::query()->with('client')->latest('id')->limit(15)->get()
                : collect(),
            'ai' => MeetlySettings::ai(),
            'aiUsage' => MeetlySettings::aiUsage(),
        ]);
    }

    /** AI clips: on/off, the Claude model and its budget per credit cycle (blank: none of its own), the renew day, the Gemini model. */
    public function saveAi(Request $request)
    {
        $request->merge([
            'claudeModel' => strtolower(trim((string) $request->input('claudeModel'))),
            'geminiModel' => strtolower(trim((string) $request->input('geminiModel'))),
        ]);
        $validator = Validator::make($request->all(), [
            'claudeModel' => ['required', 'string', 'starts_with:claude-', 'regex:'.MeetlySettings::AI_MODEL],
            'claudeBudgetUsd' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'renewDay' => ['required', 'integer', 'min:1', 'max:28'],
            'geminiModel' => ['required', 'string', 'starts_with:gemini-', 'regex:'.MeetlySettings::AI_MODEL],
        ], [
            'claudeModel.starts_with' => 'The Claude model starts with claude-, like claude-opus-5-6.',
            'claudeModel.regex' => 'The Claude model is letters, digits, dots and dashes, like claude-opus-5-6.',
            'geminiModel.starts_with' => 'The Gemini model starts with gemini-, like gemini-flash-latest.',
            'geminiModel.regex' => 'The Gemini model is letters, digits, dots and dashes, like gemini-flash-latest.',
            'claudeBudgetUsd.*' => 'The Claude budget is an amount in US dollars, 0 or more (blank: no limit of its own).',
            'renewDay.*' => 'The Claude credits renew on a day from 1 to 28.',
        ]);
        $back = redirect()->to(route('meetly-settings.index').'#ai');
        if ($validator->fails()) {
            return $back->withErrors($validator)->withInput()->with('error', $validator->errors()->first());
        }

        MeetlySettings::saveAi([
            'enabled' => $request->boolean('enabled'),
            'claudeModel' => (string) $request->input('claudeModel'),
            'claudeBudgetUsd' => $request->filled('claudeBudgetUsd') ? round((float) $request->input('claudeBudgetUsd'), 2) : null,
            'renewDay' => (int) $request->input('renewDay'),
            'geminiModel' => (string) $request->input('geminiModel'),
        ], (int) Auth::id());

        return $back->with('success', 'AI clips saved. Meetly reads them from GET /site within 10 minutes.');
    }

    public function savePlans(Request $request)
    {
        $rules = [
            'hourPack' => ['sometimes', 'array'],
            'hourPack.hours' => ['required_with:hourPack', 'integer', 'min:1', 'max:10000'],
            'hourPack.price' => ['required_with:hourPack', 'numeric', 'min:1', 'max:1000000'],
            'hourPack.priceUsd' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'hourPack.validDays' => ['required_with:hourPack', 'integer', 'min:1', 'max:3650'],
            'aiPack' => ['sometimes', 'array'],
            'aiPack.credits' => ['required_with:aiPack', 'integer', 'min:1', 'max:1000000'],
            'aiPack.price' => ['required_with:aiPack', 'numeric', 'min:1', 'max:1000000'],
            'aiPack.priceUsd' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'aiPack.validDays' => ['required_with:aiPack', 'integer', 'min:1', 'max:3650'],
            'teamPack' => ['sometimes', 'array'],
            'teamPack.price' => ['required_with:teamPack', 'numeric', 'min:1', 'max:1000000'],
            'teamPack.priceUsd' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'teamPack.seats' => ['required_with:teamPack', 'integer', 'min:1', 'max:1000'],
            'storage' => ['sometimes', 'array'],
            'storage.*' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'storageUsd' => ['sometimes', 'array'],
            'storageUsd.*' => ['required', 'numeric', 'min:0', 'max:100000'],
        ];
        foreach (MeetlySettings::PLAN_KEYS as $key) {
            $rules["plans.$key.name"] = ['required', 'string', 'max:40'];
            if ($key !== 'free') {
                $rules["plans.$key.price"] = ['required', 'numeric', 'min:0', 'max:1000000'];
                $rules["plans.$key.yearlyPrice"] = ['required', 'numeric', 'min:0', 'max:10000000'];
                $rules["plans.$key.priceUsd"] = ['sometimes', 'numeric', 'min:0', 'max:100000'];
                $rules["plans.$key.yearlyPriceUsd"] = ['sometimes', 'numeric', 'min:0', 'max:1000000'];
            }
            foreach (MeetlySettings::PLAN_INTS as $field) {
                $rules["plans.$key.$field"] = ['required', 'integer', 'min:0', 'max:100000000'];
            }
        }
        $validator = Validator::make($request->all(), $rules, [
            'storage.*.required' => 'Every storage pack needs a price (0 takes it off sale).',
        ], [
            'hourPack.hours' => 'hours per pack', 'hourPack.price' => 'webinar time price', 'hourPack.priceUsd' => 'webinar time price in US dollars',
            'hourPack.validDays' => 'days valid', 'aiPack.credits' => 'AI credits per pack', 'aiPack.price' => 'AI credits price',
            'aiPack.priceUsd' => 'AI credits price in US dollars', 'aiPack.validDays' => 'days AI credits are valid', 'teamPack.price' => 'team accounts price',
            'teamPack.priceUsd' => 'team accounts price in US dollars', 'teamPack.seats' => 'members an account may have', 'storage.*' => 'storage price', 'storageUsd.*' => 'storage price in US dollars',
        ]);
        if ($validator->fails()) {
            return redirect()->route('meetly-settings.index')->withErrors($validator)->withInput()->with('error', $validator->errors()->first());
        }

        $plans = [];
        foreach (MeetlySettings::PLAN_KEYS as $key) {
            $in = (array) $request->input("plans.$key", []);
            $plan = ['name' => trim((string) ($in['name'] ?? ''))];
            if ($key !== 'free') {
                $plan['price'] = round((float) ($in['price'] ?? 0), 2);
                $plan['yearlyPrice'] = round((float) ($in['yearlyPrice'] ?? 0), 2);
                foreach (['priceUsd', 'yearlyPriceUsd'] as $usd) {
                    if (array_key_exists($usd, $in)) {
                        $plan[$usd] = round((float) $in[$usd], 2);
                    }
                }
            }
            foreach (MeetlySettings::PLAN_INTS as $field) {
                $plan[$field] = (int) ($in[$field] ?? 0);
            }
            foreach (MeetlySettings::PLAN_BOOLS as $field) {
                $plan[$field] = ! empty($in[$field]);
            }
            $plans[$key] = $plan;
        }
        MeetlySettings::savePlans($plans, (int) Auth::id());
        if ($request->has('hourPack')) {
            MeetlySettings::saveHourPack([
                'enabled' => $request->boolean('hourPack.enabled'),
                'hours' => (int) $request->input('hourPack.hours'),
                'price' => round((float) $request->input('hourPack.price'), 2),
                'validDays' => (int) $request->input('hourPack.validDays'),
            ] + ($request->has('hourPack.priceUsd') ? ['priceUsd' => round((float) $request->input('hourPack.priceUsd'), 2)] : []), (int) Auth::id());
        }
        if ($request->has('aiPack')) {
            MeetlySettings::saveAiPack([
                'enabled' => $request->boolean('aiPack.enabled'),
                'credits' => (int) $request->input('aiPack.credits'),
                'price' => round((float) $request->input('aiPack.price'), 2),
                'validDays' => (int) $request->input('aiPack.validDays'),
            ] + ($request->has('aiPack.priceUsd') ? ['priceUsd' => round((float) $request->input('aiPack.priceUsd'), 2)] : []), (int) Auth::id());
        }
        if ($request->has('teamPack')) {
            MeetlySettings::saveTeamPack([
                'enabled' => $request->boolean('teamPack.enabled'),
                'price' => round((float) $request->input('teamPack.price'), 2),
                'seats' => (int) $request->input('teamPack.seats'),
            ] + ($request->has('teamPack.priceUsd') ? ['priceUsd' => round((float) $request->input('teamPack.priceUsd'), 2)] : []), (int) Auth::id());
        }
        if ($request->has('storage')) {
            MeetlySettings::saveStoragePrices(array_map(fn ($price) => round((float) $price, 2), (array) $request->input('storage')), (int) Auth::id());
        }
        if ($request->has('storageUsd')) {
            MeetlySettings::saveStoragePricesUsd(array_map(fn ($price) => round((float) $price, 2), (array) $request->input('storageUsd')), (int) Auth::id());
        }

        return redirect()->route('meetly-settings.index')->with('success', 'Plans and prices saved. Meetly reads them from GET /site, and new checkouts are priced from them.');
    }

    /**
     * LemonJuice's support email (shown in Meetly). How buyers pay moved to
     * Settings > Payments on 2026-12-29 (PaymentSettingsController), shared by every business.
     */
    public function savePay(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'supportEmail' => ['nullable', 'email', 'max:191'],
        ]);
        if ($validator->fails()) {
            return redirect()->route('meetly-settings.index')->withErrors($validator)->withInput()->with('error', $validator->errors()->first());
        }
        MeetlySettings::savePay(['supportEmail' => trim((string) $request->input('supportEmail', ''))], (int) Auth::id());

        return redirect()->route('meetly-settings.index')->with('success', 'Support email saved. Meetly reads it from GET /site.');
    }

    /** Reminder e-mails: on/off, which days before the end, the day it ended, the sender, the subjects and texts. */
    public function saveReminders(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'days' => ['nullable', 'array'],
            'days.*' => ['integer', Rule::in(MeetlyPlanReminders::DAY_CHOICES)],
            'from' => ['nullable', 'required_if:enabled,1', 'string', 'max:191', function (string $attribute, $value, \Closure $fail) {
                if (! MeetlyPlanReminders::validSender((string) $value)) {
                    $fail('The sender looks like "LemonJuice.io <billing@your-domain.com>" or just the e-mail address.');
                }
            }],
            'beforeSubject' => ['required', 'string', 'max:200'],
            'beforeBody' => ['required', 'string', 'max:4000'],
            'endedSubject' => ['required', 'string', 'max:200'],
            'endedBody' => ['required', 'string', 'max:4000'],
        ], [
            'from.required_if' => 'Reminders need a sender: an address on a domain your Resend account has verified.',
        ], [
            'beforeSubject' => 'subject before the end', 'beforeBody' => 'text before the end',
            'endedSubject' => 'subject when it ended', 'endedBody' => 'text when it ended',
        ]);
        $validator->after(function ($v) use ($request) {
            if ($request->boolean('enabled') && empty($request->input('days')) && ! $request->boolean('ended')) {
                $v->errors()->add('days', 'Pick at least one day before the end, or the day it ended.');
            }
        });
        if ($validator->fails()) {
            return redirect()->to(route('meetly-settings.index').'#reminders')->withErrors($validator)->withInput()->with('error', $validator->errors()->first());
        }

        MeetlyPlanReminders::save([
            'enabled' => $request->boolean('enabled'),
            'days' => array_map('intval', (array) $request->input('days', [])),
            'ended' => $request->boolean('ended'),
            'from' => trim((string) $request->input('from', '')),
            'beforeSubject' => trim((string) $request->input('beforeSubject')),
            'beforeBody' => trim((string) $request->input('beforeBody')),
            'endedSubject' => trim((string) $request->input('endedSubject')),
            'endedBody' => trim((string) $request->input('endedBody')),
        ], (int) Auth::id());

        $note = $request->boolean('enabled') && MeetlyPlanReminders::key() === '' ? ' They stay off until MEETLY_RESEND_KEY (or RESEND_KEY) is set in the environment.' : '';

        return redirect()->to(route('meetly-settings.index').'#reminders')->with('success', 'Reminder e-mails saved.'.$note);
    }

    /** Sends one reminder, with made-up details, to an address, using the saved sender and texts. */
    public function testReminder(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'to' => ['required', 'email', 'max:191'],
            'which' => ['required', Rule::in(['before', 'ended'])],
        ], [], ['to' => 'address']);
        $back = redirect()->to(route('meetly-settings.index').'#reminders');
        if ($validator->fails()) {
            return $back->withErrors($validator)->withInput()->with('error', $validator->errors()->first());
        }
        if (MeetlyPlanReminders::key() === '') {
            return $back->withInput()->with('error', 'Set MEETLY_RESEND_KEY (or RESEND_KEY) in the environment first.');
        }
        $s = MeetlyPlanReminders::settings();
        if ($s['from'] === '') {
            return $back->withInput()->with('error', 'Save a sender first.');
        }

        $to = trim((string) $request->input('to'));
        $result = MeetlyPlanReminders::deliver($s['from'], $to, MeetlyPlanReminders::preview($s, (string) $request->input('which')));
        if (! $result['ok']) {
            return $back->withInput()->with('error', 'Resend did not send it: '.$result['error']);
        }

        return $back->withInput()->with('success', 'Test e-mail sent to '.$to.'.');
    }

    /** Test connection: Meetly's GET /health (also used by the dashboard). */
    public function test(MeetlyApp $app)
    {
        if (! $app->configured()) {
            return $this->fail('Meetly is not linked yet: set MEETLY_APP_URL and MEETLY_API_TOKEN in the environment.', 422);
        }
        $result = $app->health();
        if (! $result['ok']) {
            return $this->fail($result['message'], 502);
        }
        $d = $result['data'];

        return $this->json([
            'app' => (string) ($d['app'] ?? ''),
            'version' => (string) ($d['version'] ?? ''),
            'time' => (string) ($d['time'] ?? ''),
            'users' => (int) ($d['users'] ?? 0),
            'payingUsers' => (int) ($d['payingUsers'] ?? 0),
            'mother' => (bool) ($d['mother'] ?? false),
            'eventsLinked' => app(MeetlyCallbacks::class)->configured(),
        ], 'Meetly answered.');
    }
}
