<?php

namespace App\Modules\VetDentistry\Services\Events;

use App\Modules\VetDentistry\Models\VdEvent;
use App\Services\Studio\StudioText;
use Carbon\Carbon;
use RuntimeException;

/**
 * Veterinary Dentistry > AI Event Creator (2027-01-02). Prepared, as the owner asked ("just prepare
 * this, the idea is that you set the date and what event and it will create. i will fill you up the
 * details later on"): an event is its date and what it is, the AI writes every text the event needs,
 * and its four steps wait here until their details come:
 *
 *   page    the event page on the main website (through the SEO Connector plugin, later)
 *   zoom    the Zoom meeting or webinar on the calendar (Zoom's API, later)
 *   keap    its Keap campaign / flow: the sign-up tag, confirmation, reminders, replay (Keap's API, later)
 *   report  after it: who signed up and who came, and the replay sent once it is ready
 *
 * A step's state: waiting (not built yet), drafted (the AI wrote its texts), ready (its link or id
 * is in), done, skipped.
 */
final class EventPlanner
{
    public const KINDS = [
        'webinar' => 'Webinar',
        'workshop' => 'Workshop / wet lab',
        'live_class' => 'Live class',
        'open_house' => 'Open house / Q&A',
        'other' => 'Other',
    ];

    public const STEPS = [
        'page' => ['label' => 'Event page', 'icon' => 'bx-window-alt', 'about' => 'A page on the main website for the event, with its sign-up form.'],
        'zoom' => ['label' => 'Zoom meeting', 'icon' => 'bx-video', 'about' => 'The Zoom meeting or webinar on the calendar, with its join link.'],
        'keap' => ['label' => 'Keap flow', 'icon' => 'bx-git-branch', 'about' => 'A Keap campaign: the sign-up tag, the confirmation, the reminders and the replay email.'],
        'report' => ['label' => 'Numbers & replay', 'icon' => 'bx-bar-chart-alt-2', 'about' => 'After the event: who signed up and who came, and the replay sent once it is ready.'],
    ];

    public const STATES = [
        'waiting' => ['Not built yet', 'bg-light text-dark'],
        'drafted' => ['Texts written', 'bg-info text-white'],
        'ready' => ['Ready', 'bg-primary'],
        'done' => ['Done', 'bg-success'],
        'skipped' => ['Skipped', 'bg-secondary'],
    ];

    /** The four steps as a new event has them. */
    public static function freshSteps(): array
    {
        $out = [];
        foreach (array_keys(self::STEPS) as $key) {
            $out[$key] = ['state' => 'waiting', 'note' => 'Comes once its details are set up.', 'at' => null];
        }

        return $out;
    }

    /** Its steps, with any missing one as new. */
    public static function steps(VdEvent $event): array
    {
        $have = is_array($event->steps) ? $event->steps : [];

        return array_map(fn ($s) => $s + ['state' => 'waiting', 'note' => null, 'at' => null], array_replace(self::freshSteps(), array_intersect_key($have, self::STEPS)));
    }

    public static function setStep(VdEvent $event, string $key, string $state, ?string $note = null): void
    {
        if (! isset(self::STEPS[$key]) || ! isset(self::STATES[$state])) {
            return;
        }
        $steps = self::steps($event);
        $steps[$key] = ['state' => $state, 'note' => $note, 'at' => now('Asia/Manila')->format('Y-m-d H:i:s')];
        $event->steps = $steps;
    }

    /**
     * A time typed in the event's own time zone, as the Manila time DS AXIS keeps.
     *
     * @throws RuntimeException when it is not a time
     */
    public static function toManila(string $local, string $timezone): Carbon
    {
        try {
            return Carbon::parse($local, $timezone)->timezone('Asia/Manila');
        } catch (\Throwable $e) {
            throw new RuntimeException('That is not a date and time.');
        }
    }

    /** Time zones to pick from: the ones this business uses first. */
    public static function timezones(): array
    {
        $first = ['America/New_York', 'America/Chicago', 'America/Denver', 'America/Los_Angeles', 'America/Toronto', 'Europe/London', 'Australia/Sydney', 'Asia/Manila'];

        return array_values(array_unique(array_merge($first, \DateTimeZone::listIdentifiers())));
    }

    /**
     * The AI writes the event's texts: the page, the emails of its Keap flow, the Zoom topic and
     * agenda, and the replay email. Each step with texts becomes "drafted" unless it is further on.
     *
     * @throws RuntimeException when there is no AI or its answer is not usable
     */
    public static function draft(VdEvent $event, ?string $note = null): VdEvent
    {
        if (! StudioText::available()) {
            throw new RuntimeException('Add an AI key in Studio > Settings > AI first.');
        }
        $company = (string) config('vetdentistry.company.name', 'Veterinary Dentistry');
        $start = $event->localStart();
        $system = "You write the texts for an event of {$company}, a business that teaches veterinary dentistry to veterinarians, "
            . 'veterinary technicians and clinic teams. Write clearly and warmly for busy veterinary professionals: concrete, no hype, '
            . 'no invented facts (no speakers, prices, CE credit numbers, dates or links that are not given; where one is needed, write a '
            . 'placeholder in square brackets such as [speaker name] or [registration link]). American English. '
            . 'Answer with one JSON object only, no other words.';
        $user = "The event:\n"
            . '- Title: ' . $event->title . "\n"
            . '- Kind: ' . (self::KINDS[$event->kind] ?? $event->kind) . "\n"
            . '- When: ' . ($start ? $start->format('l, F j, Y g:i A') . ' (' . $event->timezone . ')' : 'not set') . ', ' . (int) $event->durationMinutes . " minutes\n"
            . '- What it is: ' . trim((string) $event->about) . "\n"
            . ($note ? '- Note for this draft: ' . trim($note) . "\n" : '')
            . "\nWrite this JSON object:\n"
            . '{"page": {"headline": "...", "subhead": "...", "body": "2-4 short paragraphs", "bullets": ["what they will learn", "..."], "cta": "the button text"},'
            . ' "zoom": {"topic": "...", "agenda": "a short agenda, one line per part"},'
            . ' "emails": [{"key": "confirm", "when": "right after sign-up", "subject": "...", "body": "..."},'
            . ' {"key": "reminder_day", "when": "1 day before", "subject": "...", "body": "..."},'
            . ' {"key": "reminder_hour", "when": "1 hour before", "subject": "...", "body": "..."},'
            . ' {"key": "replay", "when": "when the replay is ready", "subject": "...", "body": "..."},'
            . ' {"key": "missed", "when": "to those who signed up and did not come, with the replay", "subject": "...", "body": "..."}],'
            . ' "social": "a short post announcing it, for Facebook groups"}'
            . "\nEmail bodies are plain text with {first_name}, {event_link}, {join_link} and {replay_link} where those go.";

        $answer = StudioText::complete($system, $user, 3000, 0.5, [], 120, 'medium');
        $json = self::object($answer);
        if (! is_array($json) || empty($json['page']) || empty($json['emails']) || ! is_array($json['emails'])) {
            throw new RuntimeException('The AI\'s answer could not be read. Try again.');
        }
        $drafts = [
            'page' => self::clean($json['page'] ?? [], ['headline', 'subhead', 'body', 'bullets', 'cta']),
            'zoom' => self::clean($json['zoom'] ?? [], ['topic', 'agenda']),
            'emails' => array_values(array_filter(array_map(fn ($m) => is_array($m) ? self::clean($m, ['key', 'when', 'subject', 'body']) : null, array_slice($json['emails'], 0, 8)))),
            'social' => is_string($json['social'] ?? null) ? mb_substr(trim($json['social']), 0, 3000) : null,
        ];
        $event->drafts = $drafts;
        $event->draftedAt = now('Asia/Manila');
        $event->draftError = null;
        foreach (['page' => ! empty($drafts['page']), 'zoom' => ! empty($drafts['zoom']), 'keap' => ! empty($drafts['emails'])] as $key => $has) {
            if ($has && self::steps($event)[$key]['state'] === 'waiting') {
                self::setStep($event, $key, 'drafted', 'The AI wrote its texts. Building it comes once its details are set up.');
            }
        }
        $event->save();

        return $event;
    }

    /** The first JSON object in an answer. */
    private static function object(string $text): ?array
    {
        $text = trim(preg_replace('/^```(?:json)?|```$/m', '', trim($text)));
        $a = strpos($text, '{');
        $b = strrpos($text, '}');
        if ($a === false || $b === false || $b <= $a) {
            return null;
        }
        $json = json_decode(substr($text, $a, $b - $a + 1), true);

        return is_array($json) ? $json : null;
    }

    /** Only the keys asked for, as text (a list stays a list of texts). */
    private static function clean($value, array $keys): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($keys as $k) {
            $v = $value[$k] ?? null;
            if (is_array($v)) {
                $out[$k] = array_values(array_filter(array_map(fn ($x) => is_scalar($x) ? mb_substr(trim((string) $x), 0, 500) : null, array_slice($v, 0, 12))));
            } elseif (is_scalar($v) && trim((string) $v) !== '') {
                $out[$k] = mb_substr(trim((string) $v), 0, 6000);
            }
        }

        return $out;
    }
}
