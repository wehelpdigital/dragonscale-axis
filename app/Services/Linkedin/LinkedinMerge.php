<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinComment;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;

/**
 * Merge fields for the saved messages.
 *
 *   {first_name}              the person's first name
 *   {first_name|there}        ... or "there" when it is not known
 *   {Hi|Hello|Hey}            one of these, picked at random (anything that is
 *                             not a field name is a set of variations)
 *
 * Text only: LinkedIn notes, messages and comments are plain text, so nothing
 * is escaped here. An unknown single token ({frist_name}) is left as it is, so
 * a typo shows in the preview instead of vanishing.
 */
final class LinkedinMerge
{
    public const FIELDS = [
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'full_name' => 'Full name',
        'company' => 'Company',
        'job_title' => 'Job title',
        'headline' => 'Headline',
        'location' => 'Location',
        'my_first_name' => 'My first name',
        'my_full_name' => 'My full name',
    ];

    /** @param array<string, string|null> $vars */
    public static function render(string $template, array $vars): string
    {
        $out = preg_replace_callback('/\{([^{}\n]*)\}/u', function (array $m) use ($vars) {
            $parts = explode('|', $m[1]);
            $key = strtolower(trim($parts[0]));
            if (array_key_exists($key, self::FIELDS)) {
                $value = trim((string) ($vars[$key] ?? ''));

                return $value !== '' ? $value : trim($parts[1] ?? '');
            }
            if (count($parts) > 1) {
                return $parts[array_rand($parts)];
            }

            return $m[0];
        }, str_replace("\r\n", "\n", $template));

        return self::tidy((string) $out);
    }

    /** Spaces left by an empty field ("Hi , thanks") closed up, each line trimmed. */
    public static function tidy(string $text): string
    {
        $lines = array_map(function ($line) {
            $line = preg_replace('/[ \t]{2,}/u', ' ', $line);
            $line = preg_replace('/[ \t]+([,.!?;:])/u', '$1', (string) $line);

            return trim((string) $line);
        }, explode("\n", $text));

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /** Shortened to LinkedIn's limit at a word boundary. */
    public static function fit(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > $max * 0.6 ? mb_substr($cut, 0, $space) : $cut, " ,;:-");
    }

    /** @return array<string, string> */
    public static function forProspect(LinkedinProspect $p, LinkedinSetting $s): array
    {
        [$title, $company] = self::splitHeadline($p->headline);
        $first = self::cleanName((string) ($p->firstName ?: strtok(self::stripCredentials((string) $p->fullName), ' ')));
        $last = self::cleanName((string) $p->lastName);
        $full = trim($first . ' ' . $last) ?: self::cleanName(self::stripCredentials((string) $p->fullName));

        return array_merge(self::mine($s), [
            'first_name' => $first,
            'last_name' => $last,
            'full_name' => $full,
            'company' => (string) ($p->companyName ?: $company),
            'job_title' => $title,
            'headline' => (string) $p->headline,
            'location' => (string) $p->location,
        ]);
    }

    /** @return array<string, string> */
    public static function forComment(LinkedinComment $c, LinkedinSetting $s): array
    {
        [$title, $company] = self::splitHeadline($c->authorHeadline);
        $full = self::cleanName(self::stripCredentials((string) $c->authorName));
        $first = (string) strtok($full, ' ');

        return array_merge(self::mine($s), [
            'first_name' => $first,
            'last_name' => trim(mb_substr($full, mb_strlen($first))),
            'full_name' => $full,
            'company' => $company,
            'job_title' => $title,
            'headline' => (string) $c->authorHeadline,
            'location' => '',
        ]);
    }

    /** Values for the preview on the Messages page. */
    public static function sample(LinkedinSetting $s): array
    {
        return array_merge(self::mine($s), [
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'full_name' => 'Maria Santos',
            'company' => 'Santos Trading Co.',
            'job_title' => 'Owner',
            'headline' => 'Owner at Santos Trading Co.',
            'location' => 'Quezon City, Metro Manila',
        ]);
    }

    /** @return array{0: string, 1: string} job title and company from "Owner at Acme | ..." */
    public static function splitHeadline(?string $headline): array
    {
        $first = trim((string) preg_split('/\s[|•·]\s/u', (string) $headline)[0]);
        if (preg_match('/^(.{2,}?)\s+(?:at|@)\s+(.{2,})$/iu', $first, $m)) {
            return [trim($m[1]), trim($m[2], " ,.")];
        }

        return [$first, ''];
    }

    private static function mine(LinkedinSetting $s): array
    {
        return [
            'my_first_name' => (string) ($s->meFirstName ?: strtok((string) $s->liMemberName, ' ')),
            'my_full_name' => $s->myName(),
        ];
    }

    /** "John Smith, MBA" -> "John Smith". */
    private static function stripCredentials(string $name): string
    {
        return trim((string) preg_split('/,|\s[|(]/u', $name)[0]);
    }

    /** Emoji and symbols out; "JOHN" -> "John". */
    private static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/[\p{So}\p{Cs}\x{FE0F}\x{200D}]+/u', '', $name));
        $name = trim((string) preg_replace('/\s{2,}/u', ' ', $name));
        if (mb_strlen($name) > 1 && mb_strtoupper($name) === $name && preg_match('/\p{Lu}/u', $name)) {
            $name = mb_convert_case(mb_strtolower($name), MB_CASE_TITLE);
        }

        return $name;
    }
}
