<?php

namespace App\Services\MailFlows;

use App\Models\MailFlow;
use App\Models\MailFlowContact;
use App\Models\MailFlowEvent;
use App\Models\MailFlowRun;
use App\Models\MailFlowSetting;
use App\Modules\Crm\Services\CrmFlows;
use App\Services\Sales\SalesFlows;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Email flows (2026-12-23): the email flow builder for TouristGuide.ph and Salpakan Generals.
 *
 * An audience is one business's people: 'touristguide' (businesses that sent an inquiry,
 * travelers and business owners who signed up on TouristGuide.ph) and 'salpakan' (the game's
 * players, synced from the game server into games_players). Each flow's Start step has a
 * trigger (who goes in and when); the engine (MailFlowEngine, `mailflows:run` every minute)
 * moves people through the steps and sends the emails (MailFlowSender) from the business's
 * Lead Finder mailbox or through Resend. Everything an audience differs in is described here.
 *
 * Sales & Orders' companies (2026-12-29) are audiences too, sales_* (App\Services\Sales\SalesFlows):
 * their people are the buyers in the sales ledger, their triggers an unfinished checkout, a
 * receipt that waits, a payment not accepted and a paid sale.
 *
 * The CRM's companies (2027-01-02) are audiences too, crm_{businessKey} (App\Modules\Crm\Services\CrmFlows):
 * their people are the CRM's contacts of that company, put in by hand or by a new contact, a tag
 * or a group (a newsletter or an offer).
 */
class MailFlows
{
    public const AUDIENCES = ['touristguide', 'salpakan', 'sales_lemonjuice', 'sales_anee', 'sales_touristguide', 'sales_salpakan', 'sales_store'];

    /** Triggers that start a run the moment something happens (an event, an inquiry). */
    public const EVENT_TRIGGERS = ['inquiry', 'traveler_signup', 'business_signup', 'business_published'];

    public static function installed(): bool
    {
        try {
            return Schema::hasTable('mailflow_flows') && Schema::hasTable('mailflow_runs');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Every audience: the fixed ones and one per CRM company. */
    public static function all(): array
    {
        return array_merge(self::AUDIENCES, CrmFlows::audiences());
    }

    public static function valid(string $audience): bool
    {
        return in_array($audience, self::AUDIENCES, true) || CrmFlows::is($audience);
    }

    /** What an audience is: its name, its business (config/outreach.php), its triggers, conditions and words. */
    public static function audience(string $audience): array
    {
        if (SalesFlows::is($audience)) {
            return SalesFlows::audience($audience);
        }
        if (CrmFlows::is($audience)) {
            return CrmFlows::audience($audience);
        }
        $common = [
            'conditions' => [
                'opened' => 'They opened an email of this flow',
                'clicked' => 'They clicked a link in an email of this flow',
            ],
        ];
        if ($audience === 'touristguide') {
            $site = rtrim((string) (config('services.resort_guru.frontend_url') ?: 'https://touristguide.ph'), '/');
            if (! preg_match('#^https?://#', $site) || preg_match('#\.test$|localhost#', parse_url($site, PHP_URL_HOST) ?? '')) {
                $site = 'https://touristguide.ph';
            }

            return [
                'key' => 'touristguide',
                'name' => 'TouristGuide.ph',
                'business' => 'touristguideph',
                'color' => '#1f6fa3',
                'site' => $site,
                'routes' => 'resort-guru-email',
                'crumb' => 'TouristGuide.ph',
                'triggers' => [
                    'inquiry' => 'A business sends an inquiry (List your business)',
                    'traveler_signup' => 'A traveler signs up on the site',
                    'business_signup' => 'A business owner signs up (or a traveler turns on the business tools)',
                    'business_published' => 'A business goes live on the site',
                    'newsletter' => 'A newsletter to a group',
                ],
                'segments' => [
                    'travelers' => 'Travelers who signed up',
                    'businesses' => 'Business owners',
                    'inquiries' => 'Businesses that sent an inquiry',
                    'everyone' => 'Everyone',
                ],
                'conditions' => $common['conditions'] + [
                    'business_account' => 'They have a business account',
                    'business_live' => 'They have a business live on the site',
                    'inquired' => 'They sent a business inquiry',
                ],
                'tokens' => [
                    ['token' => '{first_name}', 'label' => 'First name'],
                    ['token' => '{name}', 'label' => 'Full name'],
                    ['token' => '{email}', 'label' => 'Email'],
                    ['token' => '{business_name}', 'label' => 'Business name'],
                    ['token' => '{business_type}', 'label' => 'Business type'],
                    ['token' => '{town}', 'label' => 'Town'],
                    ['token' => '{province}', 'label' => 'Province'],
                    ['token' => '{business_link}', 'label' => 'Their business page'],
                    ['token' => '{site_link}', 'label' => 'TouristGuide.ph'],
                    ['token' => '{signup_link}', 'label' => 'Business sign-up link'],
                    ['token' => '{dashboard_link}', 'label' => 'Their dashboard link'],
                    ['token' => '{trip_link}', 'label' => 'Trip planner link'],
                ],
                'sample' => ['name' => 'Maria Santos', 'email' => 'maria@example.com', 'business_name' => 'Casa Maria Beach Resort',
                    'business_type' => 'resort', 'town' => 'San Juan', 'province' => 'La Union'],
            ];
        }

        $game = rtrim((string) config('games.salpakan.api_url'), '/');

        return [
            'key' => 'salpakan',
            'name' => (string) config('games.salpakan.name', 'Salpakan Generals'),
            'business' => 'dragonscalegames',
            'color' => '#c2255c',
            'site' => $game !== '' ? $game : 'https://dragonscalegames.com',
            'routes' => 'games-salpakan-email',
            'crumb' => 'Games',
            'triggers' => [
                'new_player' => 'A new player signs up',
                'inactive' => 'A player stops playing',
                'purchase' => 'A player buys something',
                'newsletter' => 'A newsletter to a group of players',
            ],
            'segments' => [
                'all' => 'Every player with an email',
                'active' => 'Players who played lately',
                'inactive' => 'Players who stopped playing',
                'buyers' => 'Players who bought something',
                'never_bought' => 'Players who never bought anything',
            ],
            'conditions' => $common['conditions'] + [
                'played_again' => 'They played again since they went in',
                'bought' => 'They bought something since they went in',
            ],
            'tokens' => [
                ['token' => '{first_name}', 'label' => 'Name (their username)'],
                ['token' => '{username}', 'label' => 'Username'],
                ['token' => '{email}', 'label' => 'Email'],
                ['token' => '{games_played}', 'label' => 'Matches played'],
                ['token' => '{wins}', 'label' => 'Wins'],
                ['token' => '{rank}', 'label' => 'Rank'],
                ['token' => '{days_away}', 'label' => 'Days since they last played'],
                ['token' => '{item}', 'label' => 'What they bought'],
                ['token' => '{play_link}', 'label' => 'Play link'],
            ],
            'sample' => ['name' => 'kapitan88', 'email' => 'player@example.com', 'username' => 'kapitan88', 'games_played' => '23', 'wins' => '12',
                'rank' => 'Colonel', 'days_away' => '16', 'item' => 'Bamboo board'],
        ];
    }

    /** The links every email of the audience may use. */
    public static function links(string $audience): array
    {
        if (SalesFlows::is($audience)) {
            return SalesFlows::links($audience);
        }
        if (CrmFlows::is($audience)) {
            return CrmFlows::links($audience);
        }
        $a = self::audience($audience);
        $site = $a['site'];
        if ($audience === 'touristguide') {
            return [
                'site_link' => $site,
                'signup_link' => $site . '/register?for=business',
                'dashboard_link' => $site . '/dashboard',
                'trip_link' => $site . '/dashboard/trips',
            ];
        }

        return ['play_link' => $site . '/play/'];
    }

    // ==================== settings ====================

    public const DEFAULTS = [
        // 'auto' = the business's own Lead Finder mailbox, else Resend, else the main mailbox;
        // 'main' / 'c<id>' = that Lead Finder mailbox; 'resend' = Resend with resendFrom
        'sender' => 'auto',
        'resendFrom' => '',
        'fromName' => '',
        'replyTo' => '',
        'postalAddress' => '',
        'about' => '',
        'sendFrom' => 7,
        'sendUntil' => 21,
        'dailyCap' => 300,
        'paused' => false,
        'ownerId' => null,
        // Sales & Orders: where buyers pay when a sale has no checkout page of its own ({pay_link})
        'payLink' => '',
        // Sales & Orders: the ready-made flows were made once (SalesFlows::prefill)
        'prefilled' => false,
    ];

    public static function settings(string $audience): array
    {
        $row = self::installed() ? MailFlowSetting::where('audience', $audience)->first() : null;
        $defaults = self::DEFAULTS;
        if (CrmFlows::is($audience)) {
            // the CRM's emails go from the same mailboxes as the cold emails: a lower limit to start with
            $defaults['dailyCap'] = CrmFlows::DAILY_CAP;
        }
        $v = array_merge($defaults, (array) ($row->values ?? []));
        $v['sendFrom'] = max(0, min(23, (int) $v['sendFrom']));
        $v['sendUntil'] = max($v['sendFrom'] + 1, min(24, (int) $v['sendUntil']));
        $v['dailyCap'] = max(1, min(5000, (int) $v['dailyCap']));
        $v['paused'] = (bool) $v['paused'];

        return $v;
    }

    public static function saveSettings(string $audience, array $values, ?int $by = null): array
    {
        $now = array_merge(self::settings($audience), array_intersect_key($values, self::DEFAULTS));
        if ($by) {
            $now['ownerId'] = $by;
        }
        MailFlowSetting::updateOrCreate(['audience' => $audience], ['values' => $now]);
        Cache::forget('mailflows:sender:' . $audience);

        return self::settings($audience);
    }

    // ==================== people ====================

    /**
     * The audience's contact for this address, made or brought up to date. $data adds to
     * what is known about them (later values win); an unsubscribed person stays unsubscribed.
     */
    public static function contact(string $audience, string $email, ?string $name, array $data = [], ?string $sourceType = null, ?string $sourceId = null): ?MailFlowContact
    {
        $email = mb_strtolower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $c = MailFlowContact::firstOrNew(['audience' => $audience, 'email' => $email]);
        $name = trim((string) $name);
        if ($name !== '' && (trim((string) $c->name) === '' || $sourceType === $c->sourceType)) {
            $c->name = mb_substr($name, 0, 160);
        }
        $data = array_filter($data, fn ($v) => $v !== null && $v !== '');
        $c->data = array_merge((array) ($c->data ?? []), array_map(fn ($v) => is_scalar($v) ? (is_string($v) ? mb_substr($v, 0, 300) : $v) : $v, $data));
        if ($sourceType && ! $c->sourceType) {
            $c->sourceType = $sourceType;
            $c->sourceId = $sourceId !== null ? mb_substr($sourceId, 0, 64) : null;
        }
        if (! $c->exists) {
            $c->delete_status = 'active';
        }
        $c->save();

        return $c;
    }

    // ==================== events (TouristGuide.ph) ====================

    /**
     * Something happened that may start flows: a business inquiry, a sign-up on TouristGuide.ph.
     * Stores the event (once per uuid), keeps the person's contact up to date and starts every
     * switched-on flow whose trigger it is. Returns the event row.
     */
    public static function event(string $audience, string $type, string $email, ?string $name, array $data, ?string $uuid = null, ?Carbon $at = null): ?MailFlowEvent
    {
        if (! self::installed()) {
            return null;
        }
        if ($uuid !== null && ($old = MailFlowEvent::where('uuid', $uuid)->first())) {
            return $old;
        }
        $event = MailFlowEvent::create([
            'audience' => $audience, 'type' => mb_substr($type, 0, 60), 'uuid' => $uuid, 'email' => mb_strtolower(trim($email)) ?: null,
            'payload' => $data, 'receivedAt' => $at ?? now(), 'delete_status' => 'active',
        ]);
        $trigger = self::triggerOf($type);
        $contact = self::contact($audience, $email, $name, self::flagsFor($type, $data), self::sourceOf($type), (string) ($data['account_id'] ?? $data['inquiry_id'] ?? ''));
        if (! $contact) {
            $event->update(['handledAt' => now(), 'note' => 'No valid email address.']);

            return $event;
        }
        $started = 0;
        if ($trigger) {
            foreach (MailFlow::active()->for($audience)->where('isOn', true)->where('trigger', $trigger)->get() as $flow) {
                if (self::start($flow, $contact, 'event:' . ($uuid ?: $event->id), ['event' => $type, 'eventId' => $event->id])) {
                    $started++;
                }
            }
        }
        $event->update(['handledAt' => now(), 'note' => $started ? 'Started ' . $started . ' flow' . ($started === 1 ? '' : 's') . '.' : 'No switched-on flow starts on this.']);

        return $event;
    }

    /** The trigger an event type starts. */
    public static function triggerOf(string $type): ?string
    {
        return match ($type) {
            'inquiry' => 'inquiry',
            'account.created.traveler' => 'traveler_signup',
            'account.created.business', 'account.business_enabled' => 'business_signup',
            'business.published' => 'business_published',
            default => null,
        };
    }

    private static function sourceOf(string $type): string
    {
        return $type === 'inquiry' ? 'rg_inquiry' : 'rg_account';
    }

    /** What an event says about the person, kept on their contact (the conditions read it). */
    private static function flagsFor(string $type, array $data): array
    {
        $flags = $data;
        if ($type === 'inquiry') {
            $flags['inquired'] = true;
        }
        if (in_array($type, ['account.created.business', 'account.business_enabled', 'business.created', 'business.published'], true)) {
            $flags['business_enabled'] = true;
        }
        if ($type === 'account.created.traveler') {
            $flags['traveler'] = true;
        }
        if ($type === 'business.published') {
            $flags['business_live'] = true;
        }
        if ($type === 'business.hidden') {
            $flags['business_live'] = false;
        }

        return $flags;
    }

    // ==================== runs ====================

    /**
     * Puts a person into a flow (at the step after Start), once per cycle. False when they are
     * in it already for this cycle, while another of their runs of it is still going, or when
     * they cannot be emailed.
     */
    public static function start(MailFlow $flow, MailFlowContact $contact, string $cycleKey = 'once', array $context = [], ?Carbon $now = null): bool
    {
        if (! $contact->canEmail()) {
            return false;
        }
        $now = $now ?? now();
        $graph = MailFlowGraph::from($flow->graph);
        $first = $graph->firstAfterStart();
        if (! $first) {
            return false;
        }
        $cycleKey = mb_substr($cycleKey, 0, 60);
        $q = MailFlowRun::where('flowId', $flow->id)->where('contactId', $contact->id);
        if ((clone $q)->where('cycleKey', $cycleKey)->exists() || (clone $q)->where('status', 'active')->exists()) {
            return false;
        }
        try {
            $run = new MailFlowRun([
                'flowId' => $flow->id, 'contactId' => $contact->id, 'audience' => $flow->audience, 'cycleKey' => $cycleKey,
                'status' => 'active', 'stepId' => $first, 'stepSince' => $now, 'nextAt' => $now, 'enteredAt' => $now,
                'context' => $context, 'delete_status' => 'active',
            ]);
            $run->note('Went in' . (! empty($context['why']) ? ': ' . $context['why'] : ''), $first);
            $run->save();
        } catch (\Illuminate\Database\QueryException $e) {
            return false; // the same run made at the same moment (unique flowId + contactId + cycleKey)
        }

        return true;
    }

    /** Stops every going run of a person (they unsubscribed, or the admin took them out). */
    public static function stopPerson(MailFlowContact $contact, string $why): int
    {
        $n = 0;
        foreach (MailFlowRun::where('contactId', $contact->id)->where('status', 'active')->get() as $run) {
            $run->status = 'stopped';
            $run->endedAt = now();
            $run->nextAt = null;
            $run->outcome = mb_substr($why, 0, 200);
            $run->note($why, $run->stepId);
            $run->save();
            $n++;
        }

        return $n;
    }

    // ==================== starter flows ====================

    /** The ready-made flows to start from: key => [name, trigger, graph]. */
    public static function templates(string $audience): array
    {
        return MailFlowTemplates::for($audience);
    }
}
