<?php

namespace App\Services\MailFlows;

use App\Services\Studio\StudioText;
use RuntimeException;

/**
 * Email flows: an email the AI writes for one person ("Let the AI write it" on a Send an email
 * step), with the AI chosen in Studio > Settings. It gets the step's instruction, what the
 * audience's Settings say about the business, what is known about the person and the
 * subjects of the emails they already got from the flow; it answers {subject, body} in the
 * editor's light markup.
 */
class MailFlowAi
{
    public static function available(): bool
    {
        try {
            return StudioText::available();
        } catch (\Throwable $e) {
            return false; // (Studio's settings table not there)
        }
    }

    /** @return array{subject: string, body: string} */
    public static function write(string $audience, array $step, array $values, array $earlierSubjects, array $settings): array
    {
        $a = MailFlows::audience($audience);
        $about = trim((string) $settings['about']);
        $system = 'You write one marketing or service email for ' . $a['name'] . ' to one person. '
            . 'Plain, warm, short (60 to 180 words unless told otherwise), easy English a Filipino reader likes; a little Taglish is fine when it fits. '
            . 'No made-up facts, prices, dates or promises: use only what you are given. No emojis in the subject. '
            . 'Use the links given as they are (bare https:// links on their own line); never invent a link. '
            . 'Markup: a blank line between paragraphs, "- " for list lines, **bold** for a few words. No HTML, no signature block (the footer is added). '
            . 'Answer ONLY with JSON: {"subject": "...", "body": "..."}.';
        $known = [];
        foreach ($values as $k => $v) {
            if (is_scalar($v) && trim((string) $v) !== '' && ! in_array($k, ['email'], true)) {
                $known[] = $k . ': ' . mb_substr((string) $v, 0, 200);
            }
        }
        $user = 'What this email is for:' . "\n" . trim((string) $step['instruction']) . "\n\n"
            . ($about !== '' ? 'About ' . $a['name'] . ":\n" . mb_substr($about, 0, 3000) . "\n\n" : '')
            . "What we know about the person and the links you may use:\n" . implode("\n", $known) . "\n\n"
            . ($earlierSubjects ? "Emails they already got from us (do not repeat them):\n- " . implode("\n- ", array_slice($earlierSubjects, -6)) . "\n\n" : '')
            . 'Write it now.';
        $answer = StudioText::complete($system, $user, 1400, 0.6, [], 60, 'low');
        $json = self::object($answer);
        $subject = trim((string) ($json['subject'] ?? ''));
        $body = trim((string) ($json['body'] ?? ''));
        if ($subject === '' || $body === '') {
            throw new RuntimeException('The AI did not write a subject and an email.');
        }

        return ['subject' => mb_substr($subject, 0, 250), 'body' => mb_substr($body, 0, 20000)];
    }

    /** The first JSON object in an answer (it may sit in ```json fences or a sentence). */
    public static function object(string $text): array
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $text, $m)) {
            $text = trim($m[1]);
        }
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return [];
        }
        $json = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($json) ? $json : [];
    }
}
