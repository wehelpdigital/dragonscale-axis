<?php

namespace App\Modules\OutreachEngine\Services\Flows;

/**
 * Small text helpers for AI flows: plain text to email HTML and back, the new part of a
 * reply without the quoted email under it, and the "please stop emailing me" check that
 * runs before any AI sees a reply.
 */
class FlowText
{
    /**
     * Plain text (blank line = new paragraph) as email HTML. Text that is already HTML
     * (a saved template, a pasted email) is left as it is.
     */
    public static function toHtml(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));

        if ($text === '') {
            return '';
        }

        if (self::looksLikeHtml($text)) {
            return $text;
        }

        $paragraphs = preg_split("/\n\s*\n/", $text);

        return implode("\n", array_map(function ($paragraph) {
            return '<p>' . nl2br(e(trim($paragraph)), false) . '</p>';
        }, $paragraphs));
    }

    public static function looksLikeHtml(string $text): bool
    {
        return (bool) preg_match('/<(p|br|div|table|ul|ol|li|a|strong|b|em|i|span|h[1-6])\b[^>]*>/i', $text);
    }

    /**
     * Endings a bare "name.ending" needs to become a link, so "TouristGuide.ph" or
     * "johntugare.com/pricing" does, and "e.g.", "Node.js" or "3.14" stay text.
     */
    const LINK_ENDINGS = 'com|net|org|ph|io|co|app|dev|ai|info|biz|me|us|uk|au|sg|ca|asia|shop|store|online|site|website|xyz|tech|travel|page|digital|agency|cloud|email|live|tv|link';

    /**
     * Web addresses and email addresses in email HTML as links (2026-12-17, the user: "links
     * should be automatically be sent as links"): https://..., www...., a bare
     * "name.com/path" (https:// added) and name@domain (mailto:). Only text is changed:
     * tags, their attributes, existing <a> links and <style> / <script> are left alone, and
     * a link's words are its address, so nothing hides where it goes. Safe to run twice.
     */
    public static function linkify(string $html): string
    {
        if ($html === '' || !preg_match('~https?://|www\.|@|\.[a-z]{2}~i', $html)) {
            return $html;
        }

        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $inLink = 0;
        $skip = 0;

        foreach ($parts as $i => $part) {
            if ($part === '') {
                continue;
            }

            if ($part[0] === '<') {
                if (preg_match('#^<a[\s>]#i', $part)) {
                    $inLink++;
                } elseif (preg_match('#^</a\s*>#i', $part)) {
                    $inLink = max(0, $inLink - 1);
                } elseif (preg_match('#^<(style|script|head|title|textarea)[\s>]#i', $part)) {
                    $skip++;
                } elseif (preg_match('#^</(style|script|head|title|textarea)\s*>#i', $part)) {
                    $skip = max(0, $skip - 1);
                }

                continue;
            }

            if ($inLink === 0 && $skip === 0) {
                $parts[$i] = self::linkText($part);
            }
        }

        return implode('', $parts);
    }

    /** One run of (HTML-escaped) text with its addresses made into links. */
    protected static function linkText(string $text): string
    {
        $pattern = '~(?<![\w@/.\-])(?:'
            . '(?<email>[a-z0-9._%+\-]+@[a-z0-9\-]+(?:\.[a-z0-9\-]+)*\.[a-z]{2,})(?![\w\-])'
            . '|(?<url>(?:https?://|www\.)[^\s\x{00A0}<>"]+)'
            . '|(?<bare>(?:[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?\.)+(?:' . self::LINK_ENDINGS . ')(?![\w\-])(?:[/?#][^\s\x{00A0}<>"]*)?)'
            . ')~iu';

        $out = preg_replace_callback($pattern, function ($m) {
            if (!empty($m['email'])) {
                return '<a href="mailto:' . $m['email'] . '">' . $m['email'] . '</a>';
            }

            $address = !empty($m['url']) ? $m['url'] : $m['bare'];
            $rest = '';

            // An escaped quote or bracket ends the address ("&quot;https://x.com&quot;").
            if (preg_match('/&(quot|#0*39|apos|lt|gt|nbsp);/i', $address, $cut, PREG_OFFSET_CAPTURE)) {
                $rest = substr($address, $cut[0][1]);
                $address = substr($address, 0, $cut[0][1]);
            }

            // So do the full stop, comma or closing bracket after it.
            while ($address !== '') {
                $last = substr($address, -1);
                if (strpos('.,;:!?\'"]}*', $last) !== false
                    || ($last === ')' && substr_count($address, '(') < substr_count($address, ')'))) {
                    $rest = $last . $rest;
                    $address = substr($address, 0, -1);
                    continue;
                }
                break;
            }

            if ($address === '' || !preg_match('~[a-z0-9]\.[a-z]|^https?://[^/\s]~i', $address) || preg_match('~^https?://$~i', $address)) {
                return $m[0];
            }

            $href = preg_match('~^https?://~i', $address) ? $address : 'https://' . $address;

            return '<a href="' . $href . '">' . $address . '</a>' . $rest;
        }, $text);

        return $out === null ? $text : $out;
    }

    /** Email HTML as readable plain text. */
    public static function toPlain(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html);
        $text = preg_replace('#<br\s*/?>#i', "\n", (string) $text);
        $text = preg_replace('#</(p|div|tr|h[1-6]|li)>#i', "\n\n", (string) $text);
        $text = strip_tags((string) $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text);
        $text = preg_replace("/ *\n */", "\n", (string) $text);
        $text = preg_replace("/\n{3,}/", "\n\n", (string) $text);

        return trim((string) $text);
    }

    /**
     * The new part of a reply: everything above "On <date>, <name> wrote:" or an
     * "-----Original Message-----" line, without "> " quoted lines.
     */
    public static function newPart(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = explode("\n", $text);
        $kept = [];

        foreach ($lines as $i => $line) {
            $trim = trim($line);

            if (preg_match('/^-{2,}\s*(original message|forwarded message)/i', $trim)
                || preg_match('/^On\s.+wrote:\s*$/i', $trim)
                || preg_match('/^Noong\s.+(isinulat|sumulat).*:\s*$/iu', $trim)
                || (preg_match('/^On\s.+/i', $trim) && isset($lines[$i + 1]) && preg_match('/wrote:\s*$/i', trim($lines[$i + 1])))
                || (preg_match('/^From:\s.+/i', $trim) && count($kept) > 0)) {
                break;
            }

            if (str_starts_with($trim, '>')) {
                continue;
            }

            $kept[] = $line;
        }

        $out = trim(implode("\n", $kept));

        return $out !== '' ? $out : trim($text);
    }

    /**
     * Does this reply ask us to stop, or call our email spam? Checked before any AI, so a
     * clear "remove me" is honoured even when the AI is down or the flow says otherwise.
     */
    public static function looksLikeOptOut(string $text): bool
    {
        $text = mb_strtolower(trim(self::newPart($text)));
        $text = str_replace(['’', '‘'], "'", $text);

        if ($text === '') {
            return false;
        }

        // the whole message (first line) is just "unsubscribe" / "stop" / "remove"
        $firstLine = trim((string) strtok($text, "\n"));
        if (preg_match('/^(please\s+)?(unsubscribe|stop|remove|opt\s*out)(\s+(me|us|please))?[\s.!]*$/u', $firstLine)) {
            return true;
        }

        // a clear ask anywhere; a question about unsubscribing (their guests, an app) is not one
        return (bool) preg_match(
            '/\b(unsubscribe (me|us)|please unsubscribe|opt (me|us) out|remove (me|us|my email|our email)|take (me|us) off'
            . '|stop (emailing|sending|contacting|messaging|spamming)|do not (email|contact|message) (me|us)'
            . '|don\'?t (email|contact|message) (me|us)|no more emails|this is spam'
            . '|report(ed|ing)? (you |this )?(as|for) spam|mark(ed|ing)? (you |this |it )?as spam'
            . '|wag (na )?(nyo|niyo|mo) (na )?(akong|kaming) (i-?email|email|padalhan))\b/u',
            $text
        );
    }

    /** "Re: <subject>" without stacking "Re: Re:". */
    public static function replySubject(string $subject): string
    {
        $base = trim((string) preg_replace('/^(\s*(re|fwd?|aw|sv)\s*:\s*)+/i', '', $subject));

        return 'Re: ' . ($base !== '' ? $base : 'my last email');
    }

    public static function clip(string $text, int $max): string
    {
        $text = trim($text);

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max)) . '…' : $text;
    }
}
