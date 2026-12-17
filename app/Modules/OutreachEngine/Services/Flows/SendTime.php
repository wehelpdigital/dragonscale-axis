<?php

namespace App\Modules\OutreachEngine\Services\Flows;

use App\Modules\OutreachEngine\Models\MailboxSettings;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\OutreachDecisionService;
use Carbon\Carbon;

/**
 * When a flow email goes out (2026-12-17).
 *
 * A flow set to reading times (OutreachFlow::SEND_READING, the default) sends each lead's
 * first email and follow-ups only in that lead's reading time: the morning hours when its
 * kind of business wakes up and looks at email, so ours sits on top of the inbox. The kind
 * comes from the lead's AI-sorted kind of business (aiCategory), else Google's type
 * (category). Each kind starts with a guess (GROUPS); once the open tracker has seen
 * LEARN_MIN_OPENS opens from leads of that kind, the hour they open most decides instead.
 *
 * A first email gets a random minute in the lead's next reading time on a sending day (not
 * on a weekend its flow holds emails). One that misses it (the daily limit or the gap
 * between sends was spent) waits for the start of the next one, so it goes before newer ones.
 *
 * Replies to people who wrote back keep to the sending hours of Settings > Sending (they are
 * answering now), and so does every email of a flow set to "any time in sending hours".
 */
class SendTime
{
    /** Opens from one kind of business needed before they decide its reading time. */
    const LEARN_MIN_OPENS = 12;

    const LEARN_DAYS = 120;

    /** Opens this soon after sending are left out of learning: often a mail app fetching pictures. */
    const LEARN_SKIP_MINUTES = 15;

    /** A learned reading time: from an hour before the busiest open hour to an hour into it. */
    const LEARNED_MINUTES = 120;

    const EARLIEST = 5 * 60;          // minutes past midnight

    const LATEST = 21 * 60 + 30;

    /** A fresh email's random minute stays this far from the end (room for the gap between sends). */
    const TAIL_MINUTES = 15;

    const DAYS_AHEAD = 14;

    /**
     * The starting guesses, Philippine time: a little before and while each kind wakes up and
     * reads its phone (owners of resorts and clinics early; food places later, they close late).
     * The first group whose words match the lead's kind wins (so a coffee shop is food and a
     * barber shop beauty, not shops); anything else is "other".
     */
    const GROUPS = [
        'stay' => [
            'label' => 'Resorts, hotels and places to stay',
            'start' => '05:30', 'end' => '07:30',
            'match' => '/\b(resorts?|hotels?|inns?|lodg\w*|hostels?|motels?|bed and breakfast|b ?& ?b|guest ?houses?|villas?|homestays?|pension ?houses?|apartelles?|condotels?|glamping|campgrounds?|camping|cottages?|beach\w*|travel\w*|tours?|touris\w*|dive ?shops?|diving)\b/u',
        ],
        'health' => [
            'label' => 'Clinics, dentists and health',
            'start' => '05:30', 'end' => '07:30',
            'match' => '/\b(clinics?|dent\w*|doctors?|medic\w*|hospitals?|veterinar\w*|vets?|animal|pharmac\w*|drug ?stores?|physio\w*|optic\w*|optom\w*|laborator\w*|diagnostic\w*|derma\w*|pediatric\w*|maternity|lying-in|health\w*|chiropract\w*|therap\w*)\b/u',
        ],
        'food' => [
            'label' => 'Restaurants, cafés and bars',
            'start' => '07:30', 'end' => '09:30',
            'match' => '/\b(restaurants?|resto\w*|caf(e|é)s?|coffee\w*|bars?|pubs?|grill\w*|food\w*|bakery|bakeries|bake ?shops?|eatery|eateries|kitchens?|meal\w*|catering|caterers?|pizz\w*|karinderya|carinderia|bistros?|diners?|buffets?|milk ?tea|tea ?shops?|desserts?|ice ?cream|bbq|barbecue|lechon\w*|seafood|steak\w*|ramen|sushi|canteens?|snack\w*|cakes?|pastr\w*|donuts?|takeaway|take ?out)\b/u',
        ],
        'beauty' => [
            'label' => 'Salons, spas and gyms',
            'start' => '06:30', 'end' => '08:30',
            'match' => '/\b(salons?|spas?|massage\w*|barber\w*|beauty|nails?|gyms?|fitness|yoga|pilates|wellness|skin ?care|aesthetic\w*|lash\w*|waxing|tattoo\w*|hair\w*|crossfit|boxing|martial|dance)\b/u',
        ],
        'office' => [
            'label' => 'Offices, schools and services',
            'start' => '06:00', 'end' => '08:00',
            'match' => '/\b(offices?|agenc\w*|law|lawyers?|attorneys?|accounting|accountants?|consult\w*|real ?estate|realt\w*|insurance|schools?|academ\w*|training|tutor\w*|learning|colleges?|marketing|advertising|design\w*|printing|logistics?|couriers?|construct\w*|contractors?|engineer\w*|architect\w*|software|it services|banks?|lending|financ\w*|loans?|notary|churches|church|associations?|foundations?|cooperatives?|events?|weddings?|photograph\w*|videograph\w*)\b/u',
        ],
        'shop' => [
            'label' => 'Shops and stores',
            'start' => '06:30', 'end' => '08:30',
            'match' => '/\b(stores?|shops?|mart|minimart|supermarkets?|markets?|boutiques?|retail\w*|suppl(y|ies)|hardware|dealers?|dealerships?|trading|grocer\w*|furniture|cloth\w*|apparel|electronics?|appliances?|gadgets?|cellphones?|computers?|florists?|flowers?|gifts?|toys?|pawn\w*|sari ?- ?sari|car ?wash|auto\w*|motor\w*|tires?|gas ?stations?|bikes?|bicycles?)\b/u',
        ],
        'other' => [
            'label' => 'Any other business',
            'start' => '06:00', 'end' => '08:00',
            'match' => null,
        ],
    ];

    protected OutreachSetting $settings;

    protected int $userId;

    protected ?array $windows = null;

    protected ?bool $anyReading = null;

    protected ?OutreachDecisionService $hours = null;

    public function __construct(OutreachSetting $settings)
    {
        $this->settings = $settings instanceof MailboxSettings && $settings->base ? $settings->base : $settings;
        $this->userId = (int) $this->settings->usersId;
    }

    // ==================== KINDS AND WINDOWS ====================

    /** The group key for a kind of business ("Beach Resort", "dental_clinic"). */
    public static function groupOfText(string $text): string
    {
        $text = mb_strtolower(str_replace(['_', '-'], ' ', $text));

        if (trim($text) === '') {
            return 'other';
        }

        foreach (self::GROUPS as $key => $group) {
            if ($group['match'] && preg_match($group['match'], $text)) {
                return $key;
            }
        }

        return 'other';
    }

    /** The lead's group: the AI's kind of business first, then Google's type. */
    public static function groupOf(?OutreachLead $lead): string
    {
        if (!$lead) {
            return 'other';
        }

        $ai = trim((string) $lead->aiCategory);
        $group = $ai !== '' ? self::groupOfText($ai) : 'other';

        return $group !== 'other' ? $group : self::groupOfText((string) $lead->category);
    }

    /**
     * Every group's reading time now, guessed or learned.
     *
     * @return array<string, array{key: string, label: string, start: int, end: int, learned: bool, opens: int, text: string}>
     */
    public function windows(): array
    {
        if ($this->windows !== null) {
            return $this->windows;
        }

        $learned = $this->learned();
        $windows = [];

        foreach (self::GROUPS as $key => $group) {
            $opens = (int) ($learned[$key]['opens'] ?? 0);
            $use = $opens >= self::LEARN_MIN_OPENS;
            $start = $use ? $learned[$key]['start'] : self::minutes($group['start']);
            $end = $use ? $learned[$key]['end'] : self::minutes($group['end']);

            $windows[$key] = [
                'key' => $key,
                'label' => $group['label'],
                'start' => $start,
                'end' => $end,
                'learned' => $use,
                'opens' => $opens,
                'text' => self::clock($start) . ' to ' . self::clock($end),
            ];
        }

        return $this->windows = $windows;
    }

    public function windowFor(?OutreachLead $lead): array
    {
        return $this->windows()[self::groupOf($lead)];
    }

    /** "Resorts, hotels and places to stay: 5:30 AM to 7:30 AM, a starting guess" */
    public function describe(?OutreachLead $lead): string
    {
        $w = $this->windowFor($lead);

        return $w['label'] . ': ' . $w['text'] . ', ' . ($w['learned'] ? 'learned from ' . $w['opens'] . ' opens' : 'a starting guess');
    }

    public function inWindow(?OutreachLead $lead, Carbon $at): bool
    {
        $w = $this->windowFor($lead);
        $minute = self::minuteOfDay($at);

        return $minute >= $w['start'] && $minute < $w['end'];
    }

    /**
     * Do any of this account's switched-on flows send at reading times? Then the sending
     * gate also opens in the reading times (OutreachDecisionService).
     */
    public function anyReadingFlow(): bool
    {
        if ($this->anyReading !== null) {
            return $this->anyReading;
        }

        if ($this->userId <= 0 || !OutreachFlow::tablesExist()) {
            return $this->anyReading = false;
        }

        return $this->anyReading = OutreachFlow::query()->active()->forUser($this->userId)->on()->get(['id', 'sendTimes'])
            ->contains(function (OutreachFlow $flow) {
                return $flow->usesReadingTimes();
            });
    }

    /**
     * The reading times as [start, end] minutes past midnight, when a switched-on flow uses them.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    public function spans(): array
    {
        if (!$this->anyReadingFlow()) {
            return [];
        }

        $spans = [];
        foreach ($this->windows() as $w) {
            $spans[$w['start'] . '-' . $w['end']] = [$w['start'], $w['end']];
        }

        return array_values($spans);
    }

    // ==================== PICKING THE MINUTE ====================

    /**
     * When this lead's next email may go: a minute in its next reading time, on a sending
     * day, not on a weekend the flow holds emails. Random for a fresh email; the window's
     * start (or now) for one that missed its time, so it goes before newer ones.
     */
    public function slot(OutreachFlow $flow, ?OutreachLead $lead, Carbon $from, bool $random = true): ?Carbon
    {
        $span = $this->span($flow, $lead, $from, $random);

        if (!$span) {
            return null;
        }

        [$earliest, $latest] = $span;

        if (!$random) {
            return $earliest;
        }

        $minutes = (int) floor(($latest->getTimestamp() - $earliest->getTimestamp()) / 60);

        return $earliest->copy()->addMinutes($this->randomMinute($minutes));
    }

    /**
     * The minutes slot() picks from: [earliest, latest] in the lead's next reading time on a
     * sending day the flow does not hold emails, or null when none in DAYS_AHEAD days. The
     * flow's "next email" column shows it as a range for an email not written yet (NextSend).
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    public function span(OutreachFlow $flow, ?OutreachLead $lead, Carbon $from, bool $random = true): ?array
    {
        $from = $from->copy()->timezone('Asia/Manila');
        $w = $this->windowFor($lead);
        $days = $this->settings->sendDaysArray();

        if (empty($days)) {
            return null;
        }

        for ($offset = 0; $offset <= self::DAYS_AHEAD; $offset++) {
            $day = $from->copy()->startOfDay()->addDays($offset);
            $open = $day->copy()->addMinutes($w['start']);
            $close = $day->copy()->addMinutes($w['end']);

            if (!in_array((int) $day->isoWeekday(), $days, true) || $flow->holdsEmailsAt($open)) {
                continue;
            }

            $earliest = $open->greaterThan($from) ? $open : $from->copy()->addMinute()->startOfMinute();
            $latest = $random ? $close->copy()->subMinutes(self::TAIL_MINUTES) : $close->copy()->subMinute();

            if ($earliest->greaterThan($latest)) {
                continue;
            }

            return [$earliest, $latest];
        }

        return null;
    }

    /**
     * May this email go now? null = yes; else the moment to try again.
     */
    public function waitUntil(?OutreachFlow $flow, OutreachFlowDraft $draft, ?OutreachLead $lead, Carbon $now): ?Carbon
    {
        $reading = $flow && $flow->usesReadingTimes() && $draft->purpose !== OutreachFlowDraft::PURPOSE_REPLY;

        if (!$reading) {
            $hours = $this->hours();

            return $hours->inSendingHours($now) ? null : $hours->nextSendingHours($now);
        }

        if ($this->inWindow($lead, $now)) {
            return null;
        }

        return $this->slot($flow, $lead, $now, false);
    }

    /** "today 6:42 AM", "tomorrow 6:42 AM", "Tue 6:42 AM", "Dec 30 6:42 AM". */
    public static function when(Carbon $at, ?Carbon $now = null): string
    {
        $at = $at->copy()->timezone('Asia/Manila');
        $now = ($now ? $now->copy() : Carbon::now())->timezone('Asia/Manila');
        $days = (int) $now->copy()->startOfDay()->diffInDays($at->copy()->startOfDay(), false);

        if ($days === 0) {
            $day = 'today';
        } elseif ($days === 1) {
            $day = 'tomorrow';
        } elseif ($days > 1 && $days < 7) {
            $day = $at->format('D');
        } else {
            $day = $at->format('M j');
        }

        return $day . ' ' . $at->format('g:i A');
    }

    /** About how many emails one mailbox fits in a reading time, with the gap between sends. */
    public function perWindow(): int
    {
        $min = max(0, (int) $this->settings->minDelayMinutes);
        $max = max($min, (int) $this->settings->maxDelayMinutes);
        $gap = max(1, ($min + $max) / 2);
        $length = (int) collect($this->windows())->avg(function ($w) {
            return $w['end'] - $w['start'];
        });

        return max(1, (int) floor($length / $gap));
    }

    // ==================== LEARNING FROM OPENS ====================

    /**
     * Per group: the reading time its opens show, and how many opens that is.
     *
     * @return array<string, array{start: int, end: int, opens: int}>
     */
    protected function learned(): array
    {
        if ($this->userId <= 0) {
            return [];
        }

        $logs = OutreachEmailLog::query()->active()->forUser($this->userId)
            ->where('openTracked', true)->whereNotNull('openedAt')->whereNotNull('sentAt')
            ->where('sentAt', '>=', Carbon::now('Asia/Manila')->subDays(self::LEARN_DAYS)->format('Y-m-d H:i:s'))
            ->get(['id', 'leadId', 'sentAt', 'openedAt']);

        if ($logs->isEmpty()) {
            return [];
        }

        $leads = OutreachLead::query()->forUser($this->userId)->whereIn('id', $logs->pluck('leadId')->filter()->unique()->all())
            ->get(['id', 'aiCategory', 'category'])->keyBy('id');

        $minutes = [];
        foreach ($logs as $log) {
            $sent = Carbon::parse($log->sentAt, 'Asia/Manila');
            $opened = Carbon::parse($log->openedAt, 'Asia/Manila');

            if ($opened->lessThan($sent->copy()->addMinutes(self::LEARN_SKIP_MINUTES))) {
                continue;
            }

            $minutes[self::groupOf($leads->get($log->leadId))][] = self::minuteOfDay($opened);
        }

        $learned = [];
        foreach ($minutes as $group => $list) {
            $best = null;
            $bestCount = -1;

            // the busiest hour of opens, in quarter-hour steps
            for ($s = 4 * 60; $s <= 22 * 60; $s += 15) {
                $count = 0;
                foreach ($list as $m) {
                    if ($m >= $s && $m < $s + 60) {
                        $count++;
                    }
                }
                if ($count > $bestCount) {
                    $best = $s;
                    $bestCount = $count;
                }
            }

            $start = max(self::EARLIEST, $best - 60);
            $end = $start + self::LEARNED_MINUTES;
            if ($end > self::LATEST) {
                $end = self::LATEST;
                $start = $end - self::LEARNED_MINUTES;
            }

            $learned[$group] = ['start' => $start, 'end' => $end, 'opens' => count($list)];
        }

        return $learned;
    }

    // ==================== HELPERS ====================

    protected function hours(): OutreachDecisionService
    {
        return $this->hours ??= new OutreachDecisionService($this->settings);
    }

    protected function randomMinute(int $span): int
    {
        return $span > 0 ? random_int(0, $span) : 0;
    }

    public static function minutes(string $clock): int
    {
        [$h, $m] = array_map('intval', explode(':', $clock) + [0, 0]);

        return $h * 60 + $m;
    }

    public static function minuteOfDay(Carbon $at): int
    {
        $at = $at->copy()->timezone('Asia/Manila');

        return $at->hour * 60 + $at->minute;
    }

    /** 330 -> "5:30 AM" */
    public static function clock(int $minutes): string
    {
        return Carbon::createFromTime(intdiv($minutes, 60) % 24, $minutes % 60, 0, 'Asia/Manila')->format('g:i A');
    }
}
