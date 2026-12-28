<?php

namespace App\Services\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyPlanReminder;
use App\Models\MeetlySetting;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * E-mails to Meetly clients before their paid plan ends, and on the day it ended (plans don't renew by
 * themselves). Set in Meetly > Settings > Reminder e-mails (the meetly_settings "reminders" key); sent
 * through Resend's API (MEETLY_RESEND_KEY, else RESEND_KEY / RESEND_API_KEY) by `meetly:run` every minute.
 *
 * This app sends them, not Meetly: it holds the setting, and every client's name, e-mail, plan and end date
 * (meetly_clients, which Meetly keeps up to date on sign-up, plan changes and daily).
 *
 *   settings()  enabled, days (before the end, e.g. 7 and 1), ended (the day after), from, subjects and bodies
 *   run()       what is due: of the days that have come, only the closest one is sent (a plan first seen with half
 *               a day left gets the 1-day e-mail only, not the 7-day one too); each kind once per plan period
 *               (meetly_plan_reminders); a failure is tried again twice, 15 minutes apart
 *   preview()   the e-mail with made-up details, for Settings' test send
 *
 * Merge fields: {name} {first_name} {plan} {ends} {days} {renew_link}. Bodies are plain text: they are
 * escaped, and a blank line starts a new paragraph; the Renew button is added under them.
 */
final class MeetlyPlanReminders
{
    public const DAY_CHOICES = [30, 14, 7, 3, 1];

    /** How many e-mails one run may send (the rest go the next minute). */
    public const PER_RUN = 40;

    public const MAX_ATTEMPTS = 3;

    /** Ended plans are written to for this long after they ended (a run missed for a while still catches up). */
    public const ENDED_WITHIN_DAYS = 3;

    public const FIELDS = ['{name}', '{first_name}', '{plan}', '{ends}', '{days}', '{renew_link}'];

    public const DEFAULTS = [
        'enabled' => false,
        'days' => [7, 1],
        'ended' => true,
        'from' => '',
        'beforeSubject' => 'Your LemonJuice {plan} plan ends in {days}',
        'beforeBody' => "Hi {first_name},\n\nYour LemonJuice {plan} plan ends on {ends}. Plans don't renew by themselves, so renew before then to keep your meetings of up to 10 people and everything else your plan gives you.\n\nIf it ends, your account stays, on the Free plan.",
        'endedSubject' => 'Your LemonJuice {plan} plan has ended',
        'endedBody' => "Hi {first_name},\n\nYour LemonJuice {plan} plan ended on {ends}, so your account is on the Free plan now.\n\nRenew any time to get your plan back.",
    ];

    /**
     * Meetly became LemonJuice.io on 2026-12-28. Saved settings that still hold the old default texts get
     * the new ones, and a sender named just "Meetly" is sent as "LemonJuice.io" (the address stays).
     */
    private const OLD_DEFAULTS = [
        'beforeSubject' => 'Your Meetly {plan} plan ends in {days}',
        'beforeBody' => "Hi {first_name},\n\nYour Meetly {plan} plan ends on {ends}. Plans don't renew by themselves, so renew before then to keep your meetings of up to 10 people and everything else your plan gives you.\n\nIf it ends, your account stays, on the Free plan.",
        'endedSubject' => 'Your Meetly {plan} plan has ended',
        'endedBody' => "Hi {first_name},\n\nYour Meetly {plan} plan ended on {ends}, so your account is on the Free plan now.\n\nRenew any time to get your plan back.",
    ];

    // ------------------------------------------------------------------
    // Settings

    public static function settings(): array
    {
        try {
            $saved = MeetlySetting::getJson('reminders');
        } catch (\Throwable $e) {
            $saved = [];
        }
        $s = array_replace(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        $s['enabled'] = filter_var($s['enabled'], FILTER_VALIDATE_BOOLEAN);
        $s['ended'] = filter_var($s['ended'], FILTER_VALIDATE_BOOLEAN);
        $s['days'] = array_values(array_intersect(self::DAY_CHOICES, array_map('intval', (array) $s['days'])));
        rsort($s['days']);
        foreach (['from', 'beforeSubject', 'beforeBody', 'endedSubject', 'endedBody'] as $key) {
            $s[$key] = trim((string) $s[$key]);
        }
        foreach (self::OLD_DEFAULTS as $key => $old) {
            if (str_replace("\r\n", "\n", $s[$key]) === $old) {
                $s[$key] = self::DEFAULTS[$key];
            }
        }
        $s['from'] = (string) preg_replace('/^Meetly(\s*<)/', 'LemonJuice.io$1', $s['from']);

        return $s;
    }

    public static function save(array $values, ?int $by = null): void
    {
        MeetlySetting::setJson('reminders', array_intersect_key(array_replace(self::settings(), $values), self::DEFAULTS), $by);
    }

    /** "billing@example.com" or "LemonJuice.io <billing@example.com>", as Resend takes it. */
    public static function validSender(string $from): bool
    {
        $from = trim($from);
        if ($from === '') {
            return true;
        }
        $email = preg_match('/^[^<>"]{1,100}<\s*([^<>\s]+)\s*>$/', $from, $m) ? $m[1] : $from;

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function key(): string
    {
        return trim((string) config('meetly.resend.key', ''));
    }

    /** Can e-mails go out: a Resend key and a sender. */
    public static function configured(): bool
    {
        return self::key() !== '' && self::settings()['from'] !== '';
    }

    // ------------------------------------------------------------------
    // Sending what is due

    /** @return array{sent: int, failed: int} */
    public function run(?Carbon $now = null): array
    {
        $out = ['sent' => 0, 'failed' => 0];
        $s = self::settings();
        if (! $s['enabled'] || ! self::configured() || ($s['days'] === [] && ! $s['ended'])) {
            return $out;
        }
        $now = ($now ?? MeetlyTime::now())->copy()->setTimezone(MeetlyTime::ZONE);
        $budget = self::PER_RUN;

        foreach ($this->due($s, $now) as [$client, $kind]) {
            if ($budget-- <= 0) {
                break;
            }
            $row = $this->claim($client, $kind);
            if ($row) {
                $this->send($row, $client, $s, $now) ? $out['sent']++ : $out['failed']++;
            }
        }

        $retry = MeetlyPlanReminder::query()->where('status', MeetlyPlanReminder::FAILED)->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where('updated_at', '<=', $now->copy()->subMinutes(15))->with('client')->limit(max(0, $budget))->get();
        foreach ($retry as $row) {
            if ($row->client && $this->stillDue($row, $row->client, $now)) {
                $this->send($row, $row->client, $s, $now) ? $out['sent']++ : $out['failed']++;
            }
        }

        return $out;
    }

    /**
     * Every [client, kind] that should get an e-mail now and has not had it for this plan period.
     *
     * @return list<array{0: MeetlyClient, 1: string}>
     */
    private function due(array $s, Carbon $now): array
    {
        $due = [];
        $base = MeetlyClient::query()->active()->where('status', MeetlyClient::ACTIVE)->where('plan', '!=', 'free')
            ->whereNotNull('planEndsAt')->whereNotNull('email')->where('email', 'like', '%@%')->where('email', 'not like', '%@meetly.invalid');

        if ($s['days'] !== []) {
            $clients = (clone $base)->where('planEndsAt', '>', $now)->where('planEndsAt', '<=', $now->copy()->addDays(max($s['days'])))->get();
            $had = $this->had($clients);
            foreach ($clients as $client) {
                $left = $now->diffInSeconds($client->planEndsAt, true);
                $closest = collect($s['days'])->filter(fn (int $d) => $left <= $d * 86400)->min();
                if ($closest !== null && ! isset($had[self::onceKey($client, 'before:'.$closest)])) {
                    $due[] = [$client, 'before:'.$closest];
                }
            }
        }
        if ($s['ended']) {
            $clients = (clone $base)->where('planEndsAt', '<=', $now)->where('planEndsAt', '>', $now->copy()->subDays(self::ENDED_WITHIN_DAYS))->get();
            $had = $this->had($clients);
            foreach ($clients as $client) {
                if (! isset($had[self::onceKey($client, 'ended')])) {
                    $due[] = [$client, 'ended'];
                }
            }
        }

        return $due;
    }

    /**
     * The e-mails these clients already have, keyed by onceKey(), in one query per 500 clients.
     *
     * @param  Collection<int, MeetlyClient>  $clients
     * @return array<string, true>
     */
    private function had(Collection $clients): array
    {
        $had = [];
        foreach ($clients->pluck('id')->chunk(500) as $ids) {
            MeetlyPlanReminder::query()->whereIn('clientId', $ids->all())->get(['clientId', 'kind', 'planEndsAt'])
                ->each(function (MeetlyPlanReminder $row) use (&$had) {
                    $had[$row->clientId.'|'.$row->kind.'|'.$row->planEndsAt?->format('Y-m-d H:i:s')] = true;
                });
        }

        return $had;
    }

    /** One e-mail of a kind, for the client's current plan period. */
    private static function onceKey(MeetlyClient $client, string $kind): string
    {
        return $client->id.'|'.$kind.'|'.$client->planEndsAt?->format('Y-m-d H:i:s');
    }

    /** The row for this e-mail, made first so a second run at the same moment can't send it again. */
    private function claim(MeetlyClient $client, string $kind): ?MeetlyPlanReminder
    {
        try {
            return MeetlyPlanReminder::create([
                'clientId' => $client->id, 'ref' => $client->ref, 'kind' => $kind, 'planEndsAt' => $client->planEndsAt,
                'plan' => $client->plan, 'toEmail' => $client->email, 'status' => MeetlyPlanReminder::SENDING,
            ]);
        } catch (QueryException $e) {
            return null; // made a moment ago
        }
    }

    /** A failed e-mail is tried again only while it is still about the client's current plan period. */
    private function stillDue(MeetlyPlanReminder $row, MeetlyClient $client, Carbon $now): bool
    {
        return $client->planEndsAt && $client->planEndsAt->equalTo($row->planEndsAt) && $client->plan !== 'free'
            && $client->status === MeetlyClient::ACTIVE && ($row->kind === 'ended' || $client->planEndsAt->gt($now));
    }

    private function send(MeetlyPlanReminder $row, MeetlyClient $client, array $s, Carbon $now): bool
    {
        $row->forceFill(['attempts' => (int) $row->attempts + 1])->save();
        $mail = self::render($s, $row->kind === 'ended' ? 'ended' : 'before', self::values($client, $now));
        $result = self::deliver($s['from'], (string) $client->email, $mail);

        $row->forceFill($result['ok']
            ? ['status' => MeetlyPlanReminder::SENT, 'providerId' => $result['id'], 'sentAt' => $now, 'lastError' => null]
            : ['status' => MeetlyPlanReminder::FAILED, 'lastError' => mb_substr($result['error'], 0, 2000)])->save();

        return $result['ok'];
    }

    // ------------------------------------------------------------------
    // The e-mail

    /** The merge fields' values for a client. */
    public static function values(MeetlyClient $client, Carbon $now): array
    {
        $ends = MeetlyTime::parse($client->planEndsAt);
        $seconds = $ends ? $now->diffInSeconds($ends, false) : 0;
        $days = max(1, (int) ceil($seconds / 86400));

        return [
            'name' => (string) ($client->name ?: 'there'),
            'first_name' => (string) (explode(' ', trim((string) $client->name))[0] ?: 'there'),
            'plan' => (string) (MeetlySettings::plan($client->plan)['name'] ?? ucfirst((string) $client->plan)),
            'ends' => $ends ? $ends->format('F j, Y') : '',
            'days' => $days.' '.($days === 1 ? 'day' : 'days'),
            'renew_link' => self::renewLink((string) $client->plan),
        ];
    }

    public static function renewLink(string $plan): string
    {
        $base = rtrim((string) config('meetly.app_url', ''), '/');

        return ($base !== '' ? $base : 'https://meetly.ph').'/billing?'.http_build_query(['plan' => $plan]).'#plans';
    }

    /**
     * The subject, HTML and text of one e-mail.
     *
     * @param  string  $which  before | ended
     * @return array{subject: string, html: string, text: string}
     */
    public static function render(array $s, string $which, array $values): array
    {
        $fill = fn (string $text, bool $html) => strtr($text, collect($values)->mapWithKeys(fn ($v, $k) => ['{'.$k.'}' => $html ? e($v) : $v])->all());
        $subject = mb_substr(trim(preg_replace('/\s+/', ' ', $fill($s[$which.'Subject'], false))), 0, 200);
        $body = $s[$which.'Body'];
        $link = (string) $values['renew_link'];

        $paragraphs = preg_split('/\R{2,}/', trim($body)) ?: [];
        $html = '';
        foreach ($paragraphs as $p) {
            $html .= '<p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#33342a;">'.nl2br($fill(e($p), true)).'</p>';
        }
        $html = '<!DOCTYPE html><html><body style="margin:0;padding:24px;background:#fffdf5;font-family:Arial,Helvetica,sans-serif;">'
            .'<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:16px;padding:32px;">'
            .'<div style="font-size:22px;font-weight:800;color:#1c1d16;margin-bottom:24px;">LemonJuice<span style="color:#2f9e44;">.io</span></div>'
            .$html
            .'<p style="margin:24px 0;"><a href="'.e($link).'" style="display:inline-block;background:#ffd43b;color:#1c1d16;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:999px;">'.($which === 'ended' ? 'Get my plan back' : 'Renew my plan').'</a></p>'
            .'<p style="margin:0;font-size:12px;line-height:1.6;color:#8a8772;">Pay with GCash or PayPal on your Billing page. You get this e-mail because you have a LemonJuice account.</p>'
            .'</div></body></html>';
        $text = $fill(trim($body), false)."\n\n".($which === 'ended' ? 'Get my plan back' : 'Renew my plan').': '.$link;

        return ['subject' => $subject, 'html' => $html, 'text' => $text];
    }

    /** The e-mail with made-up details (Settings' test send). */
    public static function preview(array $s, string $which): array
    {
        $plan = MeetlySettings::plan('starter')['name'] ?? 'Starter';

        return self::render($s, $which, [
            'name' => 'Juan Dela Cruz', 'first_name' => 'Juan', 'plan' => $plan,
            'ends' => MeetlyTime::now()->addDays(7)->format('F j, Y'), 'days' => '7 days', 'renew_link' => self::renewLink('starter'),
        ]);
    }

    /** @return array{ok: bool, id: ?string, error: string} */
    public static function deliver(string $from, string $to, array $mail): array
    {
        $replyTo = MeetlySettings::pay()['supportEmail'];
        try {
            $res = Http::withToken(self::key())->acceptJson()->timeout(20)->post('https://api.resend.com/emails', array_filter([
                'from' => $from,
                'to' => [$to],
                'subject' => $mail['subject'],
                'html' => $mail['html'],
                'text' => $mail['text'],
                'reply_to' => $replyTo !== '' ? $replyTo : null,
            ]));
            if ($res->successful() && $res->json('id')) {
                return ['ok' => true, 'id' => mb_substr((string) $res->json('id'), 0, 120), 'error' => ''];
            }
            $why = trim(($res->json('name') ?: 'HTTP '.$res->status()).': '.($res->json('message') ?: $res->body()));
        } catch (\Throwable $e) {
            $why = $e->getMessage();
        }

        return ['ok' => false, 'id' => null, 'error' => $why];
    }
}
