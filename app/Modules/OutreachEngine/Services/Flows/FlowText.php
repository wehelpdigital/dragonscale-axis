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
