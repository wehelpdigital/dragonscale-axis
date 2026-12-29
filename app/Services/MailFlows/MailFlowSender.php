<?php

namespace App\Services\MailFlows;

use App\Models\MailFlowContact;
use App\Models\MailFlowSend;
use App\Models\User;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Email flows: turns an email step into the email a person gets (their words filled in, the
 * light markup made HTML, links counted, an unsubscribe footer) and sends it, from the
 * business's own Lead Finder mailbox (config/outreach.php businesses: touristguideph,
 * dragonscalegames), the main Lead Finder mailbox, or Resend (RESEND_KEY / RESEND_API_KEY).
 */
class MailFlowSender
{
    /** The values {tokens} become for a person. */
    public static function values(string $audience, ?MailFlowContact $c, array $extra = []): array
    {
        $data = (array) ($c?->data ?? []);
        $name = trim((string) ($c?->name ?? ''));
        $v = MailFlows::links($audience) + [
            'name' => $name,
            'first_name' => $name !== '' ? (preg_split('/\s+/', $name)[0] ?? $name) : '',
            'email' => (string) ($c?->email ?? ''),
        ];
        foreach ($data as $k => $val) {
            if (is_scalar($val) && ! is_bool($val) && preg_match('/^[a-z_]{1,40}$/', (string) $k)) {
                $v[$k] = (string) $val;
            }
        }
        if ($audience === 'salpakan') {
            $v['username'] = $v['username'] ?? $name;
            $v['first_name'] = $v['username'] ?: $v['first_name'];
        }

        return array_merge($v, $extra);
    }

    /** "{first_name|there}": the value, or the word after | when it is empty. Unknown words become empty. */
    public static function fill(string $text, array $values): string
    {
        // two passes, so a fallback may itself be a word: {business_link|{dashboard_link}}
        for ($pass = 0; $pass < 2; $pass++) {
            $text = preg_replace_callback('/\{([a-z_]{1,40})(?:\|([^{}]{0,200}))?\}/i', function ($m) use ($values) {
                $val = trim((string) ($values[strtolower($m[1])] ?? ''));

                return $val !== '' ? $val : (string) ($m[2] ?? '');
            }, $text) ?? $text;
        }

        return $text;
    }

    /**
     * The email as it goes out: ['subject', 'html', 'text']. $token marks it (opens, clicks,
     * unsubscribe); null for a preview (links shown as they are).
     */
    public static function render(string $audience, array $step, array $values, ?string $token, array $settings): array
    {
        $a = MailFlows::audience($audience);
        $subject = trim(self::fill((string) ($step['subject'] ?? ''), $values));
        $body = self::fill((string) ($step['body'] ?? ''), $values);
        $button = trim(self::fill((string) ($step['button'] ?? ''), $values));
        $buttonUrl = trim(self::fill((string) ($step['buttonUrl'] ?? ''), $values));
        $color = $a['color'];
        // Sales & Orders: the footer names the sale's own company (a store's name for a store order)
        if (! empty($a['sales']) && trim((string) ($values['company'] ?? '')) !== '') {
            $a['name'] = trim((string) $values['company']);
        }

        $html = self::markup($body, $token);
        if ($button !== '' && preg_match('#^https?://#i', $buttonUrl)) {
            $html .= '<p style="margin:24px 0"><a href="' . e(self::track($buttonUrl, $token)) . '" style="background:' . $color . ';color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:6px;font-weight:600;display:inline-block">' . e($button) . '</a></p>';
        }
        $unsub = $token ? route('mailflow.unsubscribe', ['t' => $token]) : '#';
        $footer = '<p style="margin:0 0 6px">' . e($a['name']) . (trim((string) $settings['postalAddress']) !== '' ? ' · ' . e(trim((string) $settings['postalAddress'])) : '') . '</p>'
            . '<p style="margin:0">Don\'t want these emails? <a href="' . e($unsub) . '" style="color:#6b7280">Unsubscribe</a>.</p>';
        $pixel = $token ? '<img src="' . e(route('mailflow.open', ['t' => $token])) . '" width="1" height="1" alt="" style="display:block;border:0;width:1px;height:1px">' : '';
        $full = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e($subject) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f4f5f7">'
            . '<div style="max-width:600px;margin:0 auto;padding:24px 16px;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:16px;line-height:1.55;color:#1f2937">'
            . '<div style="background:#ffffff;border-radius:8px;padding:28px 26px;border-top:4px solid ' . $color . '">' . $html . '</div>'
            . '<div style="padding:16px 8px;font-size:12px;line-height:1.5;color:#6b7280">' . $footer . '</div>'
            . $pixel . '</div></body></html>';

        $text = trim(preg_replace("/\n{3,}/", "\n\n", strip_tags(str_replace(['</p>', '<br>', '</li>'], ["\n\n", "\n", "\n"], $html))));
        $text .= ($button !== '' && $buttonUrl !== '' ? "\n\n" . $button . ': ' . $buttonUrl : '') . "\n\n--\n" . $a['name'] . "\nUnsubscribe: " . $unsub;

        return ['subject' => $subject !== '' ? $subject : $a['name'], 'html' => $full, 'text' => html_entity_decode($text, ENT_QUOTES)];
    }

    /**
     * The light markup the editor takes: a blank line starts a paragraph, "- " lines make a
     * list, **bold**, [words](https://link), and bare https:// links become links.
     */
    public static function markup(string $body, ?string $token): string
    {
        $out = [];
        foreach (preg_split("/\n\s*\n/", trim(str_replace("\r", '', $body))) as $para) {
            $lines = array_values(array_filter(array_map('rtrim', explode("\n", $para)), fn ($l) => trim($l) !== ''));
            if (! $lines) {
                continue;
            }
            if (count(array_filter($lines, fn ($l) => preg_match('/^\s*[-*]\s+/', $l))) === count($lines)) {
                $out[] = '<ul style="margin:0 0 16px;padding-left:22px">' . implode('', array_map(fn ($l) => '<li style="margin:0 0 6px">' . self::inline(preg_replace('/^\s*[-*]\s+/', '', $l), $token) . '</li>', $lines)) . '</ul>';
                continue;
            }
            $out[] = '<p style="margin:0 0 16px">' . implode('<br>', array_map(fn ($l) => self::inline($l, $token), $lines)) . '</p>';
        }

        return implode('', $out);
    }

    private static function inline(string $line, ?string $token): string
    {
        $links = [];
        $line = preg_replace_callback('/\[([^\]]{1,200})\]\((https?:\/\/[^\s)]+)\)/i', function ($m) use (&$links, $token) {
            $links[] = '<a href="' . e(self::track($m[2], $token)) . '" style="color:#1d4ed8">' . e($m[1]) . '</a>';

            return "\x01" . (count($links) - 1) . "\x02";
        }, $line);
        $line = preg_replace_callback('/https?:\/\/[^\s<>"\x01\x02]+[^\s<>".,;:!?)\x01\x02]/i', function ($m) use (&$links, $token) {
            $links[] = '<a href="' . e(self::track($m[0], $token)) . '" style="color:#1d4ed8">' . e($m[0]) . '</a>';

            return "\x01" . (count($links) - 1) . "\x02";
        }, $line);
        $safe = e($line);
        $safe = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $safe);

        return preg_replace_callback("/\x01(\d+)\x02/", fn ($m) => $links[(int) $m[1]] ?? '', $safe);
    }

    /** A link that counts the click, then goes on to $url (signed, so it cannot send anyone elsewhere). */
    public static function track(string $url, ?string $token): string
    {
        if (! $token) {
            return $url;
        }

        return route('mailflow.click', ['t' => $token, 'u' => $url, 's' => self::sign($token, $url)]);
    }

    public static function sign(string $token, string $url): string
    {
        return substr(hash_hmac('sha256', $token . '|' . $url, (string) config('app.key')), 0, 24);
    }

    // ==================== who sends ====================

    /**
     * How the audience's emails go out now: ['type' => 'mailbox'|'resend', 'key', 'label', 'from']
     * or ['type' => null, 'problem' => 'what to set up'].
     */
    public static function sender(string $audience, ?array $settings = null): array
    {
        $s = $settings ?? MailFlows::settings($audience);
        $want = (string) $s['sender'];
        $resendKey = self::resendKey();
        $resendFrom = trim((string) $s['resendFrom']);
        $resend = $resendKey !== '' && $resendFrom !== ''
            ? ['type' => 'resend', 'key' => 'resend', 'label' => 'Resend: ' . $resendFrom, 'from' => $resendFrom] : null;
        if ($want === 'resend') {
            return $resend ?? ['type' => null, 'problem' => $resendKey === '' ? 'Resend has no key on the server (RESEND_KEY).' : 'Type the From address Resend sends from (Settings).'];
        }
        $boxes = self::boxes($s);
        if (! $boxes) {
            return $resend ?? ['type' => null, 'problem' => 'No mailbox is set up. Set one in Mailbox > Settings, or use Resend.'];
        }
        if ($want !== 'auto') {
            $box = $boxes->byKey($want);

            return $box && $box->smtpReady()
                ? ['type' => 'mailbox', 'key' => $want, 'label' => $box->label(), 'from' => $box->address()]
                : ['type' => null, 'problem' => 'The mailbox picked in Settings is not set up (Mailbox > Settings).'];
        }
        $business = MailFlows::audience($audience)['business'];
        foreach ($boxes->companies() as $company) {
            if ($company->businessKey === $business && ! $company->usesMainMailbox()) {
                $box = $boxes->byKey($company->mailboxKey());
                if ($box && $box->smtpReady()) {
                    return ['type' => 'mailbox', 'key' => $company->mailboxKey(), 'label' => $box->label(), 'from' => $box->address()];
                }
            }
        }
        if ($resend) {
            return $resend;
        }
        $main = $boxes->main();

        return $main->smtpReady()
            ? ['type' => 'mailbox', 'key' => 'main', 'label' => $main->label(), 'from' => $main->address()]
            : ['type' => null, 'problem' => 'No mailbox is set up for ' . MailFlows::audience($audience)['name'] . '. Add its company mailbox in Mailbox > Settings > Company mailboxes, or use Resend.'];
    }

    /** The Lead Finder mailboxes (null when Lead Finder is not set up). */
    public static function boxes(array $settings): ?Mailboxes
    {
        try {
            $owner = (int) ($settings['ownerId'] ?? 0) ?: (int) User::query()->min('id');
            if ($owner <= 0) {
                return null;
            }

            return new Mailboxes(OutreachSetting::forUserOrNew($owner));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Every mailbox the Settings may pick: [key => label]. */
    public static function choices(string $audience): array
    {
        $out = ['auto' => 'Automatic: ' . MailFlows::audience($audience)['name'] . '\'s own mailbox, else Resend, else the main mailbox'];
        $boxes = self::boxes(MailFlows::settings($audience));
        if ($boxes) {
            $out['main'] = $boxes->main()->label();
            foreach ($boxes->companies() as $company) {
                if (! $company->usesMainMailbox()) {
                    $box = $boxes->byKey($company->mailboxKey());
                    if ($box) {
                        $out[$company->mailboxKey()] = $box->label();
                    }
                }
            }
        }
        $out['resend'] = 'Resend (the From address below)';

        return $out;
    }

    /**
     * Sends one rendered email. @return array{ok: bool, via: string, id: ?string, error: string}
     */
    public static function deliver(string $audience, string $to, string $toName, array $mail, ?string $token, ?array $settings = null): array
    {
        $s = $settings ?? MailFlows::settings($audience);
        $who = self::sender($audience, $s);
        if (! $who['type']) {
            return ['ok' => false, 'via' => '', 'id' => null, 'error' => $who['problem'], 'setup' => true];
        }
        $headers = [];
        if ($token) {
            $headers['List-Unsubscribe'] = '<' . route('mailflow.unsubscribe', ['t' => $token]) . '>';
            $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
        }
        $fromName = trim((string) $s['fromName']) ?: MailFlows::audience($audience)['name'];
        $replyTo = trim((string) $s['replyTo']);
        if ($who['type'] === 'resend') {
            try {
                $res = Http::withToken(self::resendKey())->acceptJson()->timeout(20)->post('https://api.resend.com/emails', array_filter([
                    'from' => str_contains($who['from'], '<') ? $who['from'] : $fromName . ' <' . $who['from'] . '>',
                    'to' => [$to],
                    'subject' => $mail['subject'],
                    'html' => $mail['html'],
                    'text' => $mail['text'],
                    'reply_to' => filter_var($replyTo, FILTER_VALIDATE_EMAIL) ? $replyTo : null,
                    'headers' => $headers ?: null,
                ]));
                if ($res->successful() && $res->json('id')) {
                    return ['ok' => true, 'via' => 'resend', 'id' => mb_substr((string) $res->json('id'), 0, 190), 'error' => ''];
                }
                $why = trim(($res->json('name') ?: 'HTTP ' . $res->status()) . ': ' . ($res->json('message') ?: mb_substr($res->body(), 0, 200)));
            } catch (\Throwable $e) {
                $why = $e->getMessage();
            }

            return ['ok' => false, 'via' => 'resend', 'id' => null, 'error' => mb_substr($why, 0, 480)];
        }
        $box = self::boxes($s)?->byKey($who['key']);
        if (! $box) {
            return ['ok' => false, 'via' => $who['key'], 'id' => null, 'error' => 'The mailbox is gone.', 'setup' => true];
        }
        // (replies go to the mailbox itself: SmtpMailerService sets Reply-To to its From address)
        $settingsRow = clone $box->settings;
        if (trim((string) $s['fromName']) !== '') {
            $settingsRow->smtpFromName = $fromName;
        }
        $r = (new SmtpMailerService($settingsRow))->send($to, $toName, $mail['subject'], $mail['html'], null, [], $headers);

        return ['ok' => (bool) $r['success'], 'via' => $who['key'], 'id' => $r['messageId'] ?? null, 'error' => mb_substr((string) ($r['error'] ?? ''), 0, 480)];
    }

    /** Resend's API key (services.resend.key: RESEND_KEY, else RESEND_API_KEY). */
    public static function resendKey(): string
    {
        return trim((string) config('services.resend.key'));
    }

    public static function newToken(): string
    {
        do {
            $t = Str::random(32);
        } while (MailFlowSend::where('token', $t)->exists());

        return $t;
    }
}
