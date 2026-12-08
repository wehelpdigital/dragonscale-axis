<?php

namespace App\Http\Controllers\Meetly;

use App\Services\Meetly\MeetlyApp;
use App\Services\Meetly\MeetlyCallbacks;
use App\Services\Meetly\MeetlySettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * Meetly > Settings: the plan table (prices, limits, on sale or not) and the
 * credits (on sale, price per credit, price tiers, least and most per
 * checkout, days valid), which GET /site answers and every checkout is priced
 * from (the retired hour pack is still saved when an old form sends it); the
 * GCash account (name, number, the name as receipts print it, QR, a note for
 * the buyer), the AI receipt check, PayPal on/off (its credentials stay in the
 * environment or Games > Website > Payments), the support email; and the
 * connection to Meetly (MEETLY_APP_URL, whether MEETLY_API_TOKEN is set, and
 * a Test connection that asks Meetly's /health).
 */
class MeetlySettingsController extends MeetlyController
{
    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Settings');
        }

        $pp = MeetlySettings::paypalAccount();

        return view('meetly.settings', [
            'plans' => MeetlySettings::plans(),
            'credits' => MeetlySettings::credits(),
            'pay' => MeetlySettings::pay(),
            'qrUrl' => MeetlySettings::qrUrl(),
            'gcashReady' => MeetlySettings::gcashReady(),
            'paypal' => ['source' => $pp['source'], 'mode' => $pp['mode'], 'hasCredentials' => $pp['clientId'] !== '' && $pp['secret'] !== '', 'ready' => MeetlySettings::paypalReady()],
            'appUrl' => (string) config('meetly.app_url', ''),
            'tokenSet' => trim((string) config('meetly.api_token', '')) !== '',
            'lastHealth' => MeetlyApp::lastHealth(),
            'apiBase' => rtrim((string) config('app.url', ''), '/').'/api/meetly/v1',
        ]);
    }

    public function savePlans(Request $request)
    {
        if (is_array($request->input('credits'))) {
            $request->merge(['credits' => self::withoutBlankTiers($request->input('credits'))]);
        }
        $rules = [
            'hourPack' => ['sometimes', 'array'],
            'hourPack.hours' => ['required_with:hourPack', 'integer', 'min:1', 'max:10000'],
            'hourPack.price' => ['required_with:hourPack', 'numeric', 'min:0', 'max:1000000'],
            'hourPack.validDays' => ['required_with:hourPack', 'integer', 'min:1', 'max:3650'],
            'credits' => ['sometimes', 'array'],
            'credits.price' => ['required_with:credits', 'numeric', 'min:0.01', 'max:100000'],
            'credits.min' => ['required_with:credits', 'integer', 'min:1', 'max:1000000'],
            'credits.max' => ['required_with:credits', 'integer', 'min:1', 'max:1000000', 'gte:credits.min'],
            'credits.validDays' => ['required_with:credits', 'integer', 'min:1', 'max:3650'],
            'credits.tiers' => ['nullable', 'array', 'max:'.MeetlySettings::MAX_TIERS],
            'credits.tiers.*.from' => ['required', 'integer', 'min:2', 'max:1000000', 'distinct'],
            'credits.tiers.*.price' => ['required', 'numeric', 'min:0.01', 'max:100000'],
        ];
        foreach (MeetlySettings::PLAN_KEYS as $key) {
            $rules["plans.$key.name"] = ['required', 'string', 'max:40'];
            if ($key !== 'free') {
                $rules["plans.$key.price"] = ['required', 'numeric', 'min:0', 'max:1000000'];
                $rules["plans.$key.yearlyPrice"] = ['required', 'numeric', 'min:0', 'max:10000000'];
            }
            foreach (MeetlySettings::PLAN_INTS as $field) {
                $rules["plans.$key.$field"] = ['required', 'integer', 'min:0', 'max:100000000'];
            }
        }
        $validator = Validator::make($request->all(), $rules, [
            'credits.max.gte' => 'The most credits per checkout must be at least the least.',
            'credits.tiers.*.from.distinct' => 'Two price tiers start at the same number of credits.',
            'credits.tiers.*.from.required' => 'A price tier needs both “from” and a price.',
            'credits.tiers.*.price.required' => 'A price tier needs both “from” and a price.',
        ], [
            'hourPack.hours' => 'hours per pack', 'hourPack.price' => 'pack price', 'hourPack.validDays' => 'days valid',
            'credits.price' => 'price per credit', 'credits.min' => 'least credits per checkout', 'credits.max' => 'most credits per checkout',
            'credits.validDays' => 'days credits are valid', 'credits.tiers.*.from' => 'tier start', 'credits.tiers.*.price' => 'tier price',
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
                'hours' => (int) $request->input('hourPack.hours'),
                'price' => round((float) $request->input('hourPack.price'), 2),
                'validDays' => (int) $request->input('hourPack.validDays'),
            ], (int) Auth::id());
        }
        if ($request->has('credits')) {
            MeetlySettings::saveCredits([
                'enabled' => $request->boolean('credits.enabled'),
                'price' => round((float) $request->input('credits.price'), 2),
                'tiers' => array_map(fn (array $tier) => ['from' => (int) $tier['from'], 'price' => round((float) $tier['price'], 2)], array_values((array) $request->input('credits.tiers', []))),
                'min' => (int) $request->input('credits.min'),
                'max' => (int) $request->input('credits.max'),
                'validDays' => (int) $request->input('credits.validDays'),
            ], (int) Auth::id());
        }

        return redirect()->route('meetly-settings.index')->with('success', 'Plans and credits saved. Meetly reads them from GET /site, and new checkouts are priced from them.');
    }

    public function savePay(Request $request)
    {
        $request->merge(['gcashNumber' => preg_replace('/[\s\-]+/', '', (string) $request->input('gcashNumber'))]);
        $validator = Validator::make($request->all(), [
            'gcashName' => ['nullable', 'required_if:gcashEnabled,1', 'string', 'max:80'],
            'gcashNumber' => ['nullable', 'required_if:gcashEnabled,1', 'regex:/^(09|\+639)\d{9}$/'],
            'gcashNameOnReceipt' => ['nullable', 'string', 'max:80'],
            'gcashNote' => ['nullable', 'string', 'max:500'],
            'gcashQrFile' => ['nullable', 'image', 'max:4096'],
            'reviewHours' => ['required', 'integer', 'min:1', 'max:168'],
            'receiptGuide' => ['nullable', 'string', 'max:4000'],
            'supportEmail' => ['nullable', 'email', 'max:191'],
        ], [
            'gcashNumber.regex' => 'The GCash number looks like 09XXXXXXXXX.',
            'gcashNumber.required_if' => 'GCash needs the account number.',
            'gcashName.required_if' => 'GCash needs the account name.',
        ]);
        if ($validator->fails()) {
            return redirect()->route('meetly-settings.index')->withErrors($validator)->withInput()->with('error', $validator->errors()->first());
        }

        $old = MeetlySettings::pay();
        $values = [
            'gcashEnabled' => $request->boolean('gcashEnabled'),
            'gcashName' => trim((string) $request->input('gcashName', '')),
            'gcashNumber' => (string) preg_replace('/^\+63/', '0', (string) $request->input('gcashNumber', '')),
            'gcashNameOnReceipt' => trim((string) $request->input('gcashNameOnReceipt', '')),
            'gcashNote' => trim((string) $request->input('gcashNote', '')),
            'gcashQr' => $old['gcashQr'],
            'aiCheck' => $request->boolean('aiCheck'),
            'aiAutoApprove' => $request->boolean('aiAutoApprove'),
            'reviewHours' => (int) $request->input('reviewHours'),
            'receiptGuide' => trim((string) $request->input('receiptGuide', '')),
            'paypalEnabled' => $request->boolean('paypalEnabled'),
            'supportEmail' => trim((string) $request->input('supportEmail', '')),
        ];
        if ($request->hasFile('gcashQrFile')) {
            $values['gcashQr'] = (string) $request->file('gcashQrFile')->store('meetly/pay', 'public');
        } elseif ($request->boolean('gcashQrReset')) {
            $values['gcashQr'] = '';
        }
        if ($old['gcashQr'] !== $values['gcashQr'] && str_starts_with((string) $old['gcashQr'], 'meetly/pay/')) {
            Storage::disk('public')->delete($old['gcashQr']);
        }
        MeetlySettings::savePay($values, (int) Auth::id());

        $note = $values['paypalEnabled'] && ! MeetlySettings::paypalReady() ? ' PayPal stays off in Meetly until a PayPal account is set (MEETLY_PAYPAL_* or Games > Website > Payments).' : '';

        return redirect()->route('meetly-settings.index')->with('success', 'Payment settings saved. Meetly reads them from GET /site.'.$note);
    }

    /** The credits block of the form, without tier rows left empty (the form always shows a few). */
    private static function withoutBlankTiers(array $credits): array
    {
        $credits['tiers'] = array_values(array_filter((array) ($credits['tiers'] ?? []),
            fn ($tier) => is_array($tier) && (trim((string) ($tier['from'] ?? '')) !== '' || trim((string) ($tier['price'] ?? '')) !== '')));

        return $credits;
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
            'livekit' => (bool) ($d['livekit'] ?? false),
            'mother' => (bool) ($d['mother'] ?? false),
            'eventsLinked' => app(MeetlyCallbacks::class)->configured(),
        ], 'Meetly answered.');
    }
}
