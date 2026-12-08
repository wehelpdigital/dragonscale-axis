<?php

namespace App\Http\Controllers\Meetly;

use App\Models\MeetlyClient;
use App\Services\Meetly\MeetlyAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * The client page's Account card: password reset link, a new password, a
 * one-time sign-in link, verify e-mail, Meetly /admin access, and delete
 * (the e-mail typed to confirm). Each is a signed call to Meetly
 * (MeetlyAccounts), done at once; Meetly keeps who did it in its audit log.
 * A password is passed straight on: never stored, logged or flashed back.
 */
class MeetlyAccountController extends MeetlyController
{
    /** Link e-mails per client and kind: at most this many per 10 minutes. */
    private const SENDS = 3;

    public function action(Request $request, MeetlyAccounts $accounts)
    {
        $client = MeetlyClient::active()->where('ref', (string) $request->input('ref', ''))->first();
        if (! $client) {
            return redirect()->route('meetly-clients.index')->with('error', 'That Meetly client was not found.');
        }
        $back = redirect()->route('meetly-clients.show', ['ref' => $client->ref]);
        $action = (string) $request->input('action', '');
        if (! in_array($action, MeetlyAccounts::ACTIONS, true)) {
            return $back->with('error', 'Unknown account action.');
        }

        $validator = Validator::make($request->all(), match ($action) {
            'password' => ['password' => ['required', 'string', 'confirmed', Password::min(8), 'max:200'], 'notify' => ['nullable', 'boolean']],
            'admin' => ['make' => ['required', 'boolean']],
            'delete' => ['confirmEmail' => ['required', 'string', 'max:191']],
            default => [],
        }, [
            'password.confirmed' => 'The two passwords do not match.',
            'confirmEmail.required' => 'Type the client\'s e-mail address to confirm.',
        ]);
        if ($validator->fails()) {
            return $back->withErrors($validator, 'account')->with('error', $validator->errors()->first());
        }
        if ($action === 'delete' && mb_strtolower(trim((string) $request->input('confirmEmail'))) !== mb_strtolower((string) $client->email)) {
            return $back->with('error', 'The e-mail you typed is not this client\'s. Nothing was deleted.');
        }

        $limitKey = 'meetly-account:'.$action.':'.$client->ref;
        if (in_array($action, ['password-reset-link', 'sign-in-link'], true)) {
            if (RateLimiter::tooManyAttempts($limitKey, self::SENDS)) {
                return $back->with('error', 'That e-mail was sent '.self::SENDS.' times in the last few minutes. Try again in '
                    .max(1, (int) ceil(RateLimiter::availableIn($limitKey) / 60)).' min.');
            }
            RateLimiter::hit($limitKey, 600);
        }

        $body = match ($action) {
            'password' => ['password' => (string) $request->input('password'), 'notify' => $request->boolean('notify')],
            'admin' => ['make' => $request->boolean('make')],
            'delete' => ['confirmEmail' => trim((string) $request->input('confirmEmail'))],
            default => [],
        };
        $user = Auth::user();
        $result = $accounts->act($client->ref, $action, $body, ['name' => (string) ($user->name ?? 'DS AXIS'), 'email' => $user->email ?? null]);

        if (! $result['ok']) {
            return $back->with('error', $result['message']);
        }

        return $back->with('success', $result['message'] ?: 'Done.');
    }
}
