<?php

namespace App\Services\FbMarketplace;

use Carbon\Carbon;

/**
 * A Marketplace chat's messages as Facebook shows them (2026-12-24, the user: "not chats are get and not
 * arranged in a good way"). Facebook labels every message for screen readers:
 *
 *   "Enter, Message sent 9 December 2026, 04:27 by Lito: Is this still available?"
 *
 * Sharer 1.14.1 read those lines as the messages, every one of them "yours", with Facebook's own lines
 * among them ("Conversation details", "Sent 7h ago", the quick replies it offers, the scam notice,
 * "Lito is waiting for your response."). normalize() puts any read right: who wrote it ("by You" or
 * the buyer), when, and the words only; Facebook's own lines are left out. Sharer 1.14.2 sends them
 * already split ({from, text, at, by}); both come here.
 */
final class FbmChatLines
{
    /** Facebook's screen-reader line for one message. */
    public const SPOKEN = '/^(?:enter\s*,\s*)?message sent\s+(.+?)\s+by\s+(.+?):\s*(.*)$/isu';

    /** Facebook's own lines in a chat, whoever they show as from: never a message. */
    public const SYSTEM = '/^(?:one rich content attachment attached|to help identify and reduce scams|beware of (?:common )?scams|.{1,120}\bis waiting for your response\b|you marked (?:the|this|your) listing as\b|.{1,120}\bmarked (?:the|this) listing as\b|.{1,120} (?:started|created) this chat\b)/iu';

    /** The page's lines around the messages (only when no screen-reader line was there to go by). */
    private const PAGE = '/^(?:conversation details|(?:sent|seen|delivered)(?: \d+\s?[a-z]+ ago| by .{1,80})?|view (?:buyer|seller) profile|send a quick response|tap a response to send it\b.*)$/iu';

    /** Where Facebook offers its quick replies (shown to you, never sent): the short lines right after it are those. */
    private const QUICK = '/^(?:send a quick response|tap a response to send it)/iu';

    /**
     * @param  array<int, mixed>  $read  what the extension read, oldest first: [{from: them|me, text, at?, by?}]
     * @return list<array{from: string, text: string, at: ?Carbon, when: string, by: string}>
     */
    public static function normalize(array $read, Carbon $now, string $order = 'mdy'): array
    {
        $rows = [];
        $spoken = false;
        foreach ($read as $r) {
            if (! is_array($r)) {
                continue;
            }
            $text = trim((string) preg_replace('/\x{00a0}/u', ' ', (string) ($r['text'] ?? '')));
            if ($text === '') {
                continue;
            }
            if (preg_match(self::SPOKEN, $text, $m)) {
                $spoken = true;
                $you = self::isYou($m[2]);
                $rows[] = ['spoken' => true, 'from' => $you ? 'me' : 'them', 'text' => trim($m[3]), 'when' => trim($m[1]), 'by' => $you ? '' : trim($m[2])];

                continue;
            }
            $by = trim((string) ($r['by'] ?? ''));
            $from = $by !== '' ? (self::isYou($by) ? 'me' : 'them') : (string) ($r['from'] ?? '');
            $rows[] = ['spoken' => $by !== '', 'from' => $from, 'text' => $text, 'when' => trim((string) ($r['at'] ?? '')), 'by' => $by !== '' && ! self::isYou($by) ? $by : ''];
        }
        if ($spoken) {
            // the screen-reader lines are the chat: everything else read around them is Facebook's
            $rows = array_values(array_filter($rows, fn ($x) => $x['spoken']));
        } else {
            $kept = [];
            $skip = 0;
            $skipFrom = null;
            foreach ($rows as $x) {
                if (preg_match(self::QUICK, $x['text'])) {
                    $skip = 6;
                    $skipFrom = $x['from'];

                    continue;
                }
                if ($skip > 0 && $x['from'] === $skipFrom && mb_strlen($x['text']) <= 80) {
                    $skip--;

                    continue;
                }
                $skip = 0;
                if (preg_match(self::PAGE, $x['text'])) {
                    continue;
                }
                $kept[] = $x;
            }
            $rows = $kept;
        }
        $out = [];
        foreach ($rows as $x) {
            $text = mb_substr($x['text'], 0, 4000);
            if (! in_array($x['from'], ['them', 'me'], true) || $text === '' || preg_match(self::SYSTEM, $text)) {
                continue;
            }
            $last = $out === [] ? null : $out[count($out) - 1];
            if ($last && $last['from'] === $x['from'] && $last['text'] === $text && $last['when'] === $x['when']) {
                continue; // the same line read twice
            }
            $out[] = ['from' => $x['from'], 'text' => $text, 'at' => $x['when'] !== '' ? FbmImport::messageTime($x['when'], $now, $order) : null,
                'when' => mb_substr($x['when'], 0, 60), 'by' => mb_substr($x['by'], 0, 160)];
        }

        return $out;
    }

    /** "You" in the line: the admin's own message. */
    public static function isYou(string $name): bool
    {
        return in_array(mb_strtolower(trim($name)), ['you', 'ikaw', 'ikaw mismo', 'ako'], true);
    }

    /** The buyer's name the lines give (the one who wrote most of the messages that are not yours). */
    public static function buyerOf(array $messages): string
    {
        $n = [];
        foreach ($messages as $m) {
            if (($m['from'] ?? '') === 'them' && ($m['by'] ?? '') !== '') {
                $n[$m['by']] = ($n[$m['by']] ?? 0) + 1;
            }
        }
        arsort($n);

        return (string) (array_key_first($n) ?? '');
    }

    /** The times the lines give, for which way round the account writes a day (FbmImport::orderFrom). */
    public static function whens(array $read): array
    {
        $out = [];
        foreach ($read as $r) {
            if (is_array($r) && preg_match(self::SPOKEN, trim((string) ($r['text'] ?? '')), $m)) {
                $out[] = $m[1];
            } elseif (is_array($r) && trim((string) ($r['at'] ?? '')) !== '') {
                $out[] = (string) $r['at'];
            }
        }

        return $out;
    }
}
