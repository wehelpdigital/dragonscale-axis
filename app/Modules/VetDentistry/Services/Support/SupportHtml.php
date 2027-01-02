<?php

namespace App\Modules\VetDentistry\Services\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Customers' emails shown safely, and our replies written as HTML.
 *
 * clean(): a customer's HTML through a whitelist (DOMDocument, no package): scripts, styles, forms,
 * frames, objects and every on* attribute are dropped; links only http(s) / mailto (opened in a new
 * tab, no referrer); pictures only https or small data: images; unknown tags are unwrapped (their
 * words kept). The page shows the result inside a box; nothing in it can run.
 */
final class SupportHtml
{
    private const DROP = ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button', 'textarea',
        'select', 'option', 'link', 'meta', 'base', 'svg', 'math', 'noscript', 'template', 'video', 'audio', 'source', 'track', 'canvas', 'head', 'title', 'xml'];

    private const KEEP = ['a', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'p', 'br', 'div', 'span', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'hr', 'img', 'font', 'small', 'sub', 'sup',
        'center', 'caption', 'dl', 'dt', 'dd', 'abbr', 'address', 'cite', 'q', 'mark'];

    private const ATTRS = ['a' => ['href', 'title'], 'img' => ['src', 'alt', 'width', 'height', 'title'], 'td' => ['colspan', 'rowspan', 'align', 'valign'],
        'th' => ['colspan', 'rowspan', 'align', 'valign'], 'table' => ['border', 'cellpadding', 'cellspacing', 'width'], 'font' => ['color'],
        'p' => ['align'], 'div' => ['align'], 'ol' => ['start', 'type']];

    public static function clean(?string $html): string
    {
        $html = (string) $html;
        if (trim($html) === '') {
            return '';
        }
        if (strlen($html) > 600000) {
            $html = substr($html, 0, 600000);
        }
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8" ?><!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $body = $doc->getElementsByTagName('body')->item(0);
        if (! $body) {
            return '';
        }
        self::walk($body);
        $out = '';
        foreach (iterator_to_array($body->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }

        return trim($out);
    }

    private static function walk(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $node->removeChild($child);
                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::DROP, true)) {
                $node->removeChild($child);
                continue;
            }
            self::walk($child);
            if (! in_array($tag, self::KEEP, true)) {
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }
            self::attributes($child, $tag);
        }
    }

    private static function attributes(DOMElement $el, string $tag): void
    {
        $allowed = self::ATTRS[$tag] ?? [];
        foreach (iterator_to_array($el->attributes) as $attr) {
            $name = strtolower($attr->nodeName);
            if (! in_array($name, $allowed, true)) {
                $el->removeAttribute($attr->nodeName);
            }
        }
        if ($tag === 'a') {
            $href = trim((string) $el->getAttribute('href'));
            if ($href !== '' && ! preg_match('#^(https?://|mailto:)#i', $href)) {
                $el->removeAttribute('href');
            } elseif ($href !== '') {
                $el->setAttribute('target', '_blank');
                $el->setAttribute('rel', 'noopener noreferrer nofollow');
            }
        }
        if ($tag === 'img') {
            $src = trim((string) $el->getAttribute('src'));
            $ok = preg_match('#^https://#i', $src) || (preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i', $src) && strlen($src) < 400000);
            if (! $ok) {
                $alt = trim((string) $el->getAttribute('alt'));
                $el->parentNode?->replaceChild($el->ownerDocument->createTextNode($alt !== '' ? '[picture: ' . $alt . ']' : '[picture]'), $el);

                return;
            }
            $el->setAttribute('referrerpolicy', 'no-referrer');
            $el->setAttribute('loading', 'lazy');
        }
        foreach (['width', 'height'] as $size) {
            if ($el->hasAttribute($size) && ! preg_match('/^\d{1,4}%?$/', $el->getAttribute($size))) {
                $el->removeAttribute($size);
            }
        }
        if ($el->hasAttribute('color') && ! preg_match('/^#?[0-9a-z]{3,20}$/i', $el->getAttribute('color'))) {
            $el->removeAttribute('color');
        }
    }

    /** An email's words: its text part, else its HTML as text. */
    public static function text(?string $text, ?string $html): string
    {
        $text = trim((string) $text);
        if ($text !== '') {
            return str_replace(["\r\n", "\r"], "\n", $text);
        }

        return self::htmlToText((string) $html);
    }

    public static function htmlToText(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $html = preg_replace('#<(script|style|head)[^>]*>.*?</\1>#is', '', $html);
        $html = preg_replace('#<(br|/p|/div|/tr|/li|/h[1-6]|/blockquote)[^>]*>#i', "\n", (string) $html);
        $text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', (string) $text);
        $text = preg_replace("/ *\n */", "\n", (string) $text);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", (string) $text));
    }

    /** The new words of a reply, without the quoted earlier emails (for the AI and the list's preview). */
    public static function withoutQuotes(string $text): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
        $out = [];
        foreach ($lines as $i => $line) {
            $t = trim($line);
            $next = trim((string) ($lines[$i + 1] ?? ''));
            if ($i > 0 && (preg_match('/^On\s.{4,300}wrote:$/i', $t)
                || (preg_match('/^On\s.{4,300}$/i', $t) && preg_match('/wrote:$/i', $next))
                || preg_match('/^-{2,}\s*Original Message\s*-{2,}$/i', $t)
                || preg_match('/^_{8,}$/', $t)
                || preg_match('/^Sent from my \w+/i', $t)
                || (preg_match('/^From:\s.+/i', $t) && preg_grep('/^(Sent|Date):/i', array_map('trim', array_slice($lines, $i + 1, 4)))))) {
                break;
            }
            if (str_starts_with($t, '>')) {
                continue;
            }
            $out[] = $line;
        }
        $clean = trim(implode("\n", $out));

        return $clean !== '' ? $clean : trim($text);
    }

    /** Our reply (plain words with line breaks) as the HTML email sent, with the signature and the customer's last email quoted. */
    public static function reply(string $body, string $signature = '', ?array $quote = null): string
    {
        $html = self::paragraphs($body);
        if (trim($signature) !== '') {
            $html .= '<div style="margin-top:16px;color:#444">' . self::paragraphs($signature) . '</div>';
        }
        if ($quote && trim((string) ($quote['text'] ?? '')) !== '') {
            $text = mb_substr(self::withoutQuotes((string) $quote['text']), 0, 3000);
            $html .= '<div style="margin-top:20px;color:#666;font-size:13px">' . e((string) ($quote['intro'] ?? '')) . '</div>'
                . '<blockquote style="margin:6px 0 0;padding:0 0 0 12px;border-left:3px solid #ddd;color:#666;font-size:13px">' . nl2br(e($text), false) . '</blockquote>';
        }

        return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.55;color:#222">' . $html . '</div>';
    }

    /** Words to <p>s: escaped, links made clickable. */
    public static function paragraphs(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            return '';
        }
        $out = '';
        foreach (preg_split("/\n{2,}/", $text) as $para) {
            $out .= '<p style="margin:0 0 12px">' . nl2br(self::links(e($para)), false) . '</p>';
        }

        return $out;
    }

    /** http(s) addresses in escaped text as links. */
    public static function links(string $escaped): string
    {
        return (string) preg_replace_callback('#\bhttps?://[^\s<>"\']+#i', function ($m) {
            $url = rtrim($m[0], '.,);:!?');
            $tail = substr($m[0], strlen($url));

            return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $url . '</a>' . $tail;
        }, $escaped);
    }

    public static function preview(string $text, int $len = 140): string
    {
        $t = trim((string) preg_replace('/\s+/', ' ', self::withoutQuotes($text)));

        return mb_strlen($t) > $len ? mb_substr($t, 0, $len - 1) . '…' : $t;
    }
}
