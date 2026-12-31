<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MeetlyClient;
use App\Models\MeetlyPayment;
use App\Models\MeetlySupportTicket;
use App\Services\Meetly\MeetlyBadges;
use App\Services\Meetly\MeetlyClients;
use App\Services\Meetly\MeetlyPaymentException;
use App\Services\Meetly\MeetlyPayments;
use App\Services\Meetly\MeetlySettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * /api/meetly/v1: what Meetly reads and sends (the Meetly ⇄ DS AXIS contract
 * v1, Meetly → AXIS), signed (MeetlyApiToken). Answers {"data": …} on success
 * and {"message": "...", "errors"?: {...}} on failure.
 *
 *   GET  /site                              plans, webinar time, storage packs, the GCash and bank accounts, PayPal, support email
 *   POST /clients                           upsert one client → {ref, status, note}
 *   POST /checkouts                         a plan, webinar time or storage, priced here → Payment
 *   GET  /checkouts/{token}                 the Payment as it stands
 *   POST /checkouts/{token}/gcash           multipart: proof + payload {method?, accountId?, reference, senderNumber, senderName, ip}
 *                                           (method gcash (default) or bank: the account in Settings > Payments the buyer
 *                                           sent the money to, accountId one of the checkout's accounts, else the main one;
 *                                           senderNumber, the GCash number paid from, for GCash only)
 *   POST /checkouts/{token}/paypal          {returnUrl, cancelUrl, ip} → Payment + approveUrl
 *   POST /checkouts/{token}/paypal/capture  {orderId} → Payment
 *   POST /checkouts/{token}/cancel          pending only → Payment (cancelled)
 *   GET  /clients/{ref}/payments            newest first, at most 50
 *   POST /support                           a support ticket → {id, number}
 *   POST /ai-usage                          what AI clips spent this credit cycle (Claude, Gemini), kept for Settings
 *
 * Amounts are never taken from Meetly: MeetlyPayments computes them from Meetly > Settings.
 */
class MeetlyApiController extends Controller
{
    private const REF = '/^[A-Za-z0-9_.:\-]{1,64}$/';

    public function __construct(private MeetlyPayments $payments, private MeetlyClients $clients) {}

    public function site(): JsonResponse
    {
        return response()->json(['data' => MeetlySettings::site()]);
    }

    public function upsertClient(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ref' => ['required', 'string', 'regex:'.self::REF],
            'name' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'string', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:30'],
            'plan' => ['required', 'string', 'max:20', 'regex:/^[a-z0-9_\-]+$/'],
            'planEndsAt' => ['nullable', 'date'],
            'registeredAt' => ['nullable', 'date'],
            'lastSeenAt' => ['nullable', 'date'],
            'stats' => ['nullable', 'array'],
            'stats.meetings' => ['nullable', 'integer', 'min:0'],
            'stats.meetingMinutes' => ['nullable', 'integer', 'min:0'],
            'stats.webinarMinutes' => ['nullable', 'integer', 'min:0'],
            'stats.recordings' => ['nullable', 'integer', 'min:0'],
            'stats.storageBytes' => ['nullable', 'integer', 'min:0'],
        ], ['ref.regex' => 'The ref is 1-64 letters, digits, _ . : or -.']);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $client = $this->clients->upsert($validator->validated() + ['stats' => $request->input('stats')]);

        return response()->json(['data' => MeetlyClients::answer($client)]);
    }

    public function createCheckout(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ref' => ['required', 'string', 'regex:'.self::REF],
            'name' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'string', 'email', 'max:191'],
            'item' => ['required', 'array'],
            'item.type' => ['required', 'string', 'in:plan,hours,ai,team,storage'],
            'item.plan' => ['required_if:item.type,plan', 'nullable', 'string', 'max:20'],
            'item.months' => ['required_if:item.type,plan,team', 'nullable', 'integer', 'in:1,12'],
            'item.packs' => ['required_if:item.type,hours,ai', 'nullable', 'integer', 'min:1', 'max:'.max(MeetlySettings::maxPacks(), MeetlySettings::aiPack()['maxPacks'])],
            'item.pack' => ['required_if:item.type,storage', 'nullable', 'string', 'max:20'],
            // USD: a buyer outside the Philippines (PayPal only). Left out: pesos, as before.
            'item.currency' => ['nullable', 'string', 'in:'.implode(',', MeetlySettings::CURRENCIES)],
            'ip' => ['nullable', 'string', 'max:45'],
        ], [
            'item.type.in' => 'Choose a plan, webinar time, AI credits, team accounts or storage.',
            'item.currency.in' => 'A checkout is in PHP or USD.',
            'item.packs.required_if' => 'Say how many packs.',
            'item.pack.required_if' => 'Choose a storage pack.',
            'item.months.in' => 'A plan or team accounts are bought for 1 or 12 months.',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        return $this->answer(fn () => $this->payments->create(
            (string) $request->input('ref'),
            $request->input('name'),
            $request->input('email'),
            (array) $request->input('item'),
            $this->ip($request->input('ip'))
        ));
    }

    public function showCheckout(string $token): JsonResponse
    {
        $payment = $this->payments->find($token);

        return $payment ? response()->json(['data' => MeetlyPayments::view($payment)]) : $this->notFound();
    }

    public function gcash(Request $request, string $token): JsonResponse
    {
        $payload = json_decode((string) $request->input('payload', ''), true);
        if (! is_array($payload)) {
            return response()->json(['message' => 'Send the payment details as the "payload" field (JSON).', 'errors' => ['payload' => ['The payload field must be JSON.']]], 422);
        }

        $payload['method'] = (string) ($payload['method'] ?? 'gcash');
        $bank = $payload['method'] === 'bank';
        $validator = Validator::make(['proof' => $request->file('proof')] + $payload, [
            'proof' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:'.(int) config('meetly.proof_max_kb', 8192)],
            'method' => ['required', 'in:gcash,bank'],
            'accountId' => ['nullable', 'integer', 'min:1'],
            'reference' => ['required', 'string', 'max:64'],
            'senderNumber' => [$bank ? 'nullable' : 'required', 'string', 'max:20', function ($attribute, $value, $fail) use ($bank) {
                if (! $bank && MeetlyPayments::mobile((string) $value) === null) {
                    $fail('The number you paid from looks like 09XX XXX XXXX.');
                }
            }],
            'senderName' => ['nullable', 'string', 'max:100'],
            'ip' => ['nullable', 'string', 'max:45'],
        ], [
            'proof.required' => 'Choose the screenshot of your receipt.',
            'proof.mimetypes' => 'Upload the receipt as a picture (JPG, PNG or WebP).',
            'proof.max' => 'That picture is too big (8 MB at most). A screenshot is enough.',
            'reference.required' => 'Type the reference number from your receipt.',
            'senderNumber.required' => 'Type the GCash number you paid from.',
            'method.in' => 'Choose GCash or a bank transfer.',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $payment = $this->payments->find($token);
        if (! $payment) {
            return $this->notFound();
        }

        return $this->answer(fn () => $this->payments->submitProof(
            $payment,
            $payload['method'],
            isset($payload['accountId']) ? (int) $payload['accountId'] : null,
            $request->file('proof'),
            (string) $payload['reference'],
            isset($payload['senderNumber']) ? (string) $payload['senderNumber'] : null,
            isset($payload['senderName']) ? (string) $payload['senderName'] : null,
            $this->ip($payload['ip'] ?? null)
        ));
    }

    public function paypal(Request $request, string $token): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'returnUrl' => ['required', 'url:https,http', 'max:500'],
            'cancelUrl' => ['required', 'url:https,http', 'max:500'],
            'ip' => ['nullable', 'string', 'max:45'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $payment = $this->payments->find($token);
        if (! $payment) {
            return $this->notFound();
        }

        try {
            $started = $this->payments->startPaypal($payment, (string) $request->input('returnUrl'), (string) $request->input('cancelUrl'), $this->ip($request->input('ip')));
        } catch (MeetlyPaymentException $e) {
            return $this->refused($e);
        }

        return response()->json(['data' => MeetlyPayments::view($started['payment']), 'approveUrl' => $started['approveUrl']]);
    }

    public function paypalCapture(Request $request, string $token): JsonResponse
    {
        $validator = Validator::make($request->all(), ['orderId' => ['required', 'string', 'max:40']]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $payment = $this->payments->find($token);
        if (! $payment) {
            return $this->notFound();
        }

        return $this->answer(fn () => $this->payments->capturePaypal($payment, (string) $request->input('orderId')));
    }

    public function cancel(string $token): JsonResponse
    {
        $payment = $this->payments->find($token);
        if (! $payment) {
            return $this->notFound();
        }

        return $this->answer(fn () => $this->payments->cancel($payment));
    }

    public function clientPayments(string $ref): JsonResponse
    {
        $payments = MeetlyPayment::active()->where('ref', $ref)->orderByDesc('id')->limit(50)->get();
        $due = $payments->filter(fn (MeetlyPayment $p) => $p->isDue());
        if ($due->isNotEmpty()) {
            MeetlyPayment::whereIn('id', $due->pluck('id'))->where('status', MeetlyPayment::PENDING)->update(['status' => MeetlyPayment::EXPIRED]);
            $payments = MeetlyPayment::active()->where('ref', $ref)->orderByDesc('id')->limit(50)->get();
        }

        return response()->json(['data' => $payments->map(fn (MeetlyPayment $p) => MeetlyPayments::view($p))->values()]);
    }

    public function support(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ref' => ['nullable', 'string', 'regex:'.self::REF],
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'string', 'email', 'max:191'],
            'subject' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string', 'max:10000'],
            'category' => ['required', 'string', 'in:'.implode(',', array_keys((array) config('meetly.support_categories')))],
        ], ['category.in' => 'Choose billing, technical, account, sales or other.']);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $ref = $request->input('ref');
        $client = $ref ? MeetlyClient::where('ref', $ref)->first() : null;
        $ticket = MeetlySupportTicket::create([
            'ref' => $ref ?: null,
            'clientId' => $client?->id,
            'name' => trim((string) $request->input('name')),
            'email' => trim((string) $request->input('email')),
            'subject' => trim((string) $request->input('subject')),
            'message' => trim((string) $request->input('message')),
            'category' => (string) $request->input('category'),
            'status' => MeetlySupportTicket::OPEN,
            'delete_status' => 'active',
        ]);
        $ticket->forceFill(['number' => MeetlySupportTicket::numberFor($ticket->id)])->save();
        MeetlyBadges::forget();

        return response()->json(['data' => ['id' => $ticket->id, 'number' => $ticket->number]]);
    }

    /**
     * Meetly's AI spending in the current cycle of the Claude credits (sent every 10 minutes
     * by meetly:sync): US dollars, calls and tokens per provider, whether each key is set,
     * the minutes of video read, and why Claude is skipped now (out of credit), if it is.
     */
    public function aiUsage(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'cycle' => ['required', 'array'],
            'cycle.from' => ['required', 'date'],
            'cycle.until' => ['required', 'date'],
            'claude' => ['required', 'array'],
            'gemini' => ['required', 'array'],
            '*.usd' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            '*.calls' => ['nullable', 'integer', 'min:0'],
            '*.failed' => ['nullable', 'integer', 'min:0'],
            '*.inputTokens' => ['nullable', 'integer', 'min:0'],
            '*.outputTokens' => ['nullable', 'integer', 'min:0'],
            'keys' => ['required', 'array'],
            'keys.claude' => ['required', 'boolean'],
            'keys.gemini' => ['required', 'boolean'],
            'minutes' => ['nullable', 'integer', 'min:0'],
            'runs' => ['nullable', 'integer', 'min:0'],
            'claudeOff' => ['nullable', 'string', 'max:200'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $side = fn (array $x): array => [
            'usd' => round((float) ($x['usd'] ?? 0), 6),
            'calls' => (int) ($x['calls'] ?? 0),
            'failed' => (int) ($x['failed'] ?? 0),
            'inputTokens' => (int) ($x['inputTokens'] ?? 0),
            'outputTokens' => (int) ($x['outputTokens'] ?? 0),
        ];
        MeetlySettings::saveAiUsage([
            'cycle' => ['from' => (string) $request->input('cycle.from'), 'until' => (string) $request->input('cycle.until')],
            'claude' => $side((array) $request->input('claude')),
            'gemini' => $side((array) $request->input('gemini')),
            'keys' => ['claude' => $request->boolean('keys.claude'), 'gemini' => $request->boolean('keys.gemini')],
            'minutes' => (int) $request->input('minutes', 0),
            'runs' => (int) $request->input('runs', 0),
            'claudeOff' => $request->filled('claudeOff') ? trim((string) $request->input('claudeOff')) : null,
        ]);

        return response()->json(['data' => ['saved' => true]]);
    }

    // ------------------------------------------------------------------

    private function answer(callable $step): JsonResponse
    {
        try {
            $payment = $step();
        } catch (MeetlyPaymentException $e) {
            return $this->refused($e);
        }

        return response()->json(['data' => MeetlyPayments::view($payment)]);
    }

    private function refused(MeetlyPaymentException $e): JsonResponse
    {
        return response()->json(array_filter(['message' => $e->getMessage(), 'errors' => $e->errors ?: null]), $e->status);
    }

    private function invalid($validator): JsonResponse
    {
        return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'That checkout was not found.'], 404);
    }

    private function ip($ip): ?string
    {
        $ip = is_scalar($ip) ? trim((string) $ip) : '';

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }
}
