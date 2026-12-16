<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Services\Flows\FlowText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The Inbox's spam scorer, the server half (the page scores the words itself as you type,
 * and asks this for the two checks only a server can do):
 *
 *  1. Apache SpamAssassin's own score, rule by rule, through Postmark's free public
 *     checker (spamcheck.postmarkapp.com). The reply is built as an inbox receives it:
 *     From the company's mailbox, a placeholder To (never the lead's address), the subject,
 *     a plain text and an HTML part. 5 points or more is spam by SpamAssassin's default.
 *     Its network blocklist lookups do not run there, so those rules never count.
 *  2. The sending domain's SPF, DMARC and MX records (Gmail and Yahoo's sender rules).
 *
 * Both are kept a while (SpamAssassin by the exact words for a week, DNS for six hours),
 * so typing the same thing twice never asks twice.
 */
class SpamScore
{
    public const SPAM_AT = 5.0;

    public const CHECK_AT = 2.5;

    private const POSTMARK = 'https://spamcheck.postmarkapp.com/filter';

    /** Rules that only say how this check was run, not anything about the email. */
    private const SETUP_RULES = '/^(URIBL_BLOCKED|URIBL_\w*BLOCKED\w*|RCVD_IN_\w+|DNSWL_BLOCKED|NO_RELAYS|NO_RECEIVED|\w+_BLOCKED_OPENDNS|HTML_MESSAGE|MISSING_MID|MISSING_DATE)$/';

    /** SpamAssassin's terse rule names, said plainly, with what to do. */
    private const RULE_WORDS = [
        'SUBJ_ALL_CAPS' => ['The subject is in capital letters.', 'Write it in normal case.'],
        'UPPERCASE_50_75' => ['Half or more of the words are in capitals.', 'Use capitals only where they belong.'],
        'UPPERCASE_75_100' => ['Most of the words are in capitals.', 'Use capitals only where they belong.'],
        'PLING_QUERY' => ['The subject has "!?" or "?!".', 'One mark is enough.'],
        'LOTS_OF_MONEY' => ['Talk of big amounts of money.', 'Fine for a price; avoid "millions", "cash" and the like.'],
        'MONEY_NOHTML' => ['Money talk in a plain email.', 'Keep money words to what the email is about.'],
        'FREEMAIL_FROM' => ['Sent from a free mailbox address.', 'Send from the company\'s own domain.'],
        'DEAR_SOMETHING' => ['It opens with "Dear ..." the way spam often does.', 'Greet them by name.'],
        'GUARANTEED_100_PERCENT' => ['It says "100% guaranteed".', 'Drop the guarantee wording.'],
        'FREE_QUOTE_INSTANT' => ['Offers a free instant quote.', 'Say what they get in plain words.'],
        'BODY_SINGLE_WORD' => ['The email is a single word.', 'Write at least a sentence or two.'],
        'EMPTY_MESSAGE' => ['The email has no words.', 'Write the reply.'],
        'URI_PHISH' => ['A link looks like a phishing link.', 'Link only to your own site and well known ones.'],
        'ADVANCE_FEE_2_NEW_MONEY' => ['Wording like advance fee scams, with talk of money.', 'Talk about their business, not about earning money.'],
        'ADVANCE_FEE_3_NEW_MONEY' => ['Wording like advance fee scams, with talk of money.', 'Talk about their business, not about earning money.'],
        'ADVANCE_FEE_4_NEW_MONEY' => ['Wording like advance fee scams, with talk of money.', 'Talk about their business, not about earning money.'],
        'MIME_HTML_ONLY' => ['The email has only an HTML version.', 'Nothing to do: a plain text version goes with it.'],
        'MPART_ALT_DIFF' => ['The HTML and plain text versions differ.', 'Nothing to do unless it stays.'],
        'TVD_SPACE_RATIO' => ['Odd spacing between the words.', 'Type it normally; avoid spaced-out words.'],
        'BODY_8BITS' => ['Many unusual characters.', 'Keep to plain letters and common emoji.'],
        'HTML_MIME_NO_HTML_TAG' => ['The HTML part has no <html> tag.', 'Nothing to do: that is how replies are sent.'],
        'T_REMOTE_IMAGE' => ['A picture loads from the web.', 'Fine in moderation.'],
        'SHORTENER_SHORT_IMG' => ['A short email with a shortened link.', 'Link to the page itself.'],
    ];

    /**
     * SpamAssassin's verdict on one reply.
     *
     * @return array{available: bool, score: ?float, rules: array, error: ?string}
     */
    public static function assassin(string $fromName, string $fromEmail, string $subject, string $text): array
    {
        $raw = self::message($fromName, $fromEmail, $subject, $text);
        $key = 'outreach:spam:' . md5($fromEmail . "\n" . $subject . "\n" . $text);
        $hit = Cache::get($key);

        if (is_array($hit)) {
            return $hit;
        }

        try {
            $res = Http::timeout(20)->connectTimeout(6)->acceptJson()->post(self::POSTMARK, ['email' => $raw, 'options' => 'long']);
            $json = $res->json();

            if (!$res->successful() || !is_array($json) || empty($json['success'])) {
                throw new \RuntimeException('the checker answered ' . $res->status() . (is_array($json) && isset($json['message']) ? ': ' . $json['message'] : ''));
            }
        } catch (\Throwable $e) {
            return ['available' => false, 'score' => null, 'rules' => [],
                'error' => 'SpamAssassin could not be reached just now (' . Str::limit($e->getMessage(), 120) . '). The quick check on this page still works.'];
        }

        $rules = [];

        foreach (self::parseReport((string) ($json['report'] ?? '')) as $rule) {
            if (preg_match(self::SETUP_RULES, $rule['name']) || abs($rule['points']) < 0.05) {
                continue;
            }

            [$plain, $fix] = self::RULE_WORDS[$rule['name']] ?? [null, null];
            $rules[] = ['name' => $rule['name'], 'points' => $rule['points'], 'says' => $rule['text'], 'plain' => $plain, 'fix' => $fix];
        }

        usort($rules, function ($a, $b) {
            return $b['points'] <=> $a['points'];
        });

        $out = ['available' => true, 'score' => round((float) ($json['score'] ?? 0), 1), 'rules' => $rules, 'error' => null];
        Cache::put($key, $out, now()->addDays(7));

        return $out;
    }

    /**
     * The sending domain's SPF, DMARC and MX, as Gmail and Yahoo look at them.
     *
     * @return array<int, array{key: string, label: string, status: string, message: string}>
     */
    public static function sender(string $fromEmail): array
    {
        $dns = app(DnsAuthService::class);
        $domain = $dns->domainFromEmail($fromEmail);

        if ($domain === '') {
            return [['key' => 'from', 'label' => 'Sending address', 'status' => 'fail', 'message' => 'This mailbox has no From address yet.']];
        }

        // Kept 6 hours when all is well, 5 minutes when something is missing: the owner is
        // likely adding it right now (2026-12-17: "No DMARC record found" stayed 6 hours after
        // the record was added). v2: drops what the 6-hour keep still held.
        $key = 'outreach:spam:dns:v2:' . $domain;
        $kept = Cache::get($key);
        if (is_array($kept)) {
            return $kept;
        }

        try {
            $check = $dns->check($domain, 'google');
        } catch (\Throwable $e) {
            return [['key' => 'dns', 'label' => 'Sender records', 'status' => 'warn', 'message' => 'Could not read ' . $domain . '\'s DNS just now.']];
        }

        $rows = [];
        foreach (['spf' => 'SPF', 'dmarc' => 'DMARC', 'mx' => 'MX (can receive replies)'] as $part => $label) {
            $row = $check[$part] ?? null;
            if ($row) {
                $rows[] = ['key' => $part, 'label' => $label, 'status' => (string) $row['status'], 'message' => (string) $row['message']];
            }
        }

        $allWell = !empty($rows) && !in_array(false, array_map(function ($r) { return $r['status'] === DnsAuthService::STATUS_PASS; }, $rows), true);
        Cache::put($key, $rows, $allWell ? now()->addHours(6) : now()->addMinutes(5));

        return $rows;
    }

    /** The reply as an inbox receives it (a placeholder recipient, never the lead's address). */
    public static function message(string $fromName, string $fromEmail, string $subject, string $text): string
    {
        $enc = function (string $s) {
            return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
        };
        $fromEmail = filter_var($fromEmail, FILTER_VALIDATE_EMAIL) ? $fromEmail : 'reply@example.com';
        $domain = Str::after($fromEmail, '@') ?: 'example.com';
        $html = '<html><body>' . self::toHtml($text) . '</body></html>';
        $boundary = 'axr' . md5($text . $subject);
        $name = trim(preg_replace('/[\r\n"]+/', ' ', $fromName));

        return implode("\r\n", [
            'From: ' . ($name !== '' ? '"' . $enc($name) . '" ' : '') . '<' . $fromEmail . '>',
            'To: Owner <owner@example.com>',
            'Subject: ' . $enc(trim(preg_replace('/[\r\n]+/', ' ', $subject)) ?: '(no subject)'),
            'Date: ' . now()->toRfc2822String(),
            'Message-ID: <' . substr($boundary, 3, 24) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            '',
            '--' . $boundary,
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            quoted_printable_encode($text),
            '--' . $boundary,
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            quoted_printable_encode($html),
            '--' . $boundary . '--',
            '',
        ]);
    }

    /** Plain text typed in the Inbox as the HTML that is sent: paragraphs, line breaks and its addresses as links. */
    public static function toHtml(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));

        if ($text === '') {
            return '';
        }

        return FlowText::linkify(implode("\n", array_map(function ($paragraph) {
            return '<p>' . nl2br(e(trim($paragraph)), false) . '</p>';
        }, preg_split("/\n\s*\n/", $text))));
    }

    /** SpamAssassin's report table: " pts rule  description", a description running on over lines. */
    private static function parseReport(string $report): array
    {
        $rows = [];

        foreach (preg_split('/\r?\n/', $report) as $line) {
            if (preg_match('/^\s*(-?\d+(?:\.\d+)?)\s+([A-Z][A-Z0-9_]+)\s+(.*)$/', $line, $m)) {
                $rows[] = ['points' => (float) $m[1], 'name' => $m[2], 'text' => trim($m[3])];
            } elseif ($rows && preg_match('/^\s{12,}(\S.*)$/', $line, $m)) {
                $rows[count($rows) - 1]['text'] = trim($rows[count($rows) - 1]['text'] . ' ' . trim($m[1]));
            }
        }

        return $rows;
    }
}
