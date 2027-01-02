<?php

namespace App\Modules\Crm\Services;

use App\Models\MailFlow;
use App\Models\MailFlowContact;
use App\Models\MailFlowRun;
use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmTag;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Services\MailFlows\MailFlowGraph;
use App\Services\MailFlows\MailFlows;
use App\Services\MailFlows\MailFlowSender;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * The CRM's email flows (2027-01-02): the Email flows engine (App\Services\MailFlows) with one
 * audience per company of ours, crm_{businessKey} (crm_touristguideph, crm_anee, ...), pages
 * /crm-email-{businessKey}-*. Its people are the CRM's contacts of that company; each is a
 * mailflow_contacts row (sourceType crm_contact, sourceId the contact's id) whose words
 * ({first_name}, {business_name}, the custom fields...) are read again before every step.
 *
 * The Start step's triggers:
 *   manual       only the people put in from the CRM (one, the ticked ones or all that match)
 *   new_contact  someone becomes a contact of the company (from Lead Finder, by hand, a CSV)
 *   tagged       someone gets a tag
 *   newsletter   a group: everyone, live emails, replied, leads or everyone with a tag
 *
 * Nobody the CRM may not email goes in or gets the next email: "Do not email", a bounce,
 * Lead Finder's do-not-email list, an unsubscribe from the company's emails, a deleted contact
 * or one no longer of that company (check()). The emails go from the company's own mailbox
 * (Mailbox > Settings > Company mailboxes), else Resend, else the main mailbox (MailFlowSender).
 */
final class CrmFlows
{
    public const PREFIX = 'crm_';

    public const SOURCE_TYPE = 'crm_contact';

    public const TRIGGERS = ['manual', 'new_contact', 'tagged', 'newsletter'];

    public const SEGMENTS = [
        'everyone' => 'Everyone who can be emailed',
        'live' => 'Live emails (they replied, clicked or opened)',
        'replied' => 'They replied',
        'leads' => 'Everyone tagged Lead',
        'tag' => 'Everyone with a tag (pick it)',
    ];

    /** The CRM's daily limit per company to start with (Settings of its Email flows): these go from the same mailboxes as the cold emails. */
    public const DAILY_CAP = 60;

    public static function is(?string $audience): bool
    {
        $audience = (string) $audience;

        return str_starts_with($audience, self::PREFIX) && isset(self::map()[$audience]);
    }

    /** audience => business key, for every company of ours. */
    private static function map(): array
    {
        $out = [];
        foreach (array_keys(Crm::companies()) as $key) {
            $out[self::audienceOf($key)] = $key;
        }

        return $out;
    }

    /** Every CRM audience, one per company. */
    public static function audiences(): array
    {
        return array_keys(self::map());
    }

    /**
     * The Email flows' audience of a company: "crm_" + its key. The mailflow_ tables keep 20
     * characters, so a key longer than 16 is cut to 11 and 5 of its md5 are added
     * (fridaytechtambayan -> crm_fridaytecht + 5 characters).
     */
    public static function audienceOf(string $businessKey): string
    {
        return self::PREFIX . (strlen($businessKey) <= 16 ? $businessKey : substr($businessKey, 0, 11) . substr(md5($businessKey), 0, 5));
    }

    public static function businessOf(string $audience): string
    {
        return self::map()[$audience] ?? substr($audience, strlen(self::PREFIX));
    }

    public static function routes(string $audience): string
    {
        return 'crm-email-' . self::businessOf($audience);
    }

    /** What a CRM audience is (MailFlows::audience() hands these here). */
    public static function audience(string $audience): array
    {
        $key = self::businessOf($audience);
        $c = Crm::company($key) ?? ['name' => $key, 'color' => '#556ee6', 'website' => ''];
        $tokens = Crm::tokens();
        $tokens[] = ['token' => '{site_link}', 'label' => $c['name'] . '\'s website'];

        return [
            'key' => $audience,
            'name' => $c['name'],
            'business' => $key,
            'color' => $c['color'],
            'site' => rtrim((string) $c['website'], '/'),
            'routes' => self::routes($audience),
            'crumb' => 'CRM',
            'crm' => true,
            'crmBusiness' => $key,
            'triggers' => [
                'manual' => 'People I put in from the CRM',
                'new_contact' => 'Someone becomes a contact of ' . $c['name'],
                'tagged' => 'Someone gets a tag',
                'newsletter' => 'A newsletter or offer to a group',
            ],
            'segments' => self::SEGMENTS,
            'conditions' => [
                'opened' => 'They opened an email of this flow',
                'clicked' => 'They clicked a link in an email of this flow',
                'replied' => 'They wrote back to one of our mailboxes since they went in',
                'live' => 'Their email is live (they replied, clicked or opened)',
            ],
            'tokens' => $tokens,
            'sample' => ['name' => 'Maria Santos', 'email' => 'maria@example.com', 'first_name' => 'Maria', 'last_name' => 'Santos',
                'business_name' => 'Casa Maria Beach Resort', 'town' => 'San Juan', 'province' => 'La Union', 'category' => 'Resort'],
        ];
    }

    public static function links(string $audience): array
    {
        $site = self::audience($audience)['site'];

        return $site !== '' ? ['site_link' => $site] : [];
    }

    /** The Start step's tag choices (the editor). */
    public static function tagOptions(): array
    {
        return CrmTag::active()->orderBy('tagOrder')->orderBy('name')->get(['id', 'name'])
            ->map(fn ($t) => ['value' => (string) $t->id, 'label' => $t->name])->values()->all();
    }

    public const SOURCES = ['' => 'From anywhere', 'leadfinder' => 'Only from Lead Finder', 'manual' => 'Only added by hand', 'import' => 'Only from a CSV file'];

    // ==================== the contact in a flow ====================

    /** The words of a contact's emails: {first_name}, {business_name}, the custom fields by key. */
    public static function values(CrmContact $c): array
    {
        $name = $c->name();
        $v = [
            'name' => $name,
            'first_name' => trim((string) $c->firstName) !== '' ? trim((string) $c->firstName) : ($name !== '' ? (preg_split('/\s+/u', $name)[0] ?? '') : ''),
            'last_name' => (string) $c->lastName,
            'email' => (string) $c->email,
            'business_name' => (string) $c->businessName,
            'job_title' => (string) $c->jobTitle,
            'phone' => (string) $c->phone,
            'website' => (string) $c->website,
            'town' => (string) $c->town,
            'province' => (string) $c->province,
            'country' => (string) $c->country,
            'category' => (string) $c->category,
        ];
        $types = Crm::fields()->pluck('type', 'fieldKey')->all();
        foreach ((array) ($c->fields ?? []) as $k => $val) {
            if (! isset($types[$k]) || ! is_scalar($val)) {
                continue;
            }
            $v[$k] = $types[$k] === 'checkbox' ? ((string) $val === '1' ? 'Yes' : 'No') : (string) $val;
        }

        return array_map(fn ($x) => mb_substr((string) $x, 0, 300), $v);
    }

    /** The contact as a person of the company's email flows (made or brought up to date). */
    public static function mailContact(CrmContact $c, string $audience): ?MailFlowContact
    {
        if (! $c->email) {
            return null;
        }
        $mc = MailFlows::contact($audience, (string) $c->email, $c->label(), [], self::SOURCE_TYPE, (string) $c->id);
        if ($mc) {
            $mc->data = self::values($c);
            $mc->name = mb_substr($c->name() ?: (string) $c->email, 0, 160);
            if ($mc->sourceType !== self::SOURCE_TYPE) {
                $mc->sourceType = self::SOURCE_TYPE;
                $mc->sourceId = (string) $c->id;
            }
            if ($mc->isDirty()) {
                $mc->save();
            }
        }

        return $mc;
    }

    public static function crmContactOf(MailFlowContact $mc): ?CrmContact
    {
        if ($mc->sourceType === self::SOURCE_TYPE && (int) $mc->sourceId > 0) {
            $c = CrmContact::find((int) $mc->sourceId);
            if ($c && mb_strtolower((string) $c->email) === mb_strtolower((string) $mc->email)) {
                return $c;
            }
        }

        return CrmContact::where('email', mb_strtolower((string) $mc->email))->first();
    }

    // ==================== the engine's questions ====================

    /**
     * Before each step: why the run stops now (the contact may not get this company's emails
     * any more), or null; the contact's words are read again too.
     */
    public static function check(MailFlowRun $run, array $d, Carbon $now): ?string
    {
        $mc = MailFlowContact::find($run->contactId);
        $c = $mc ? self::crmContactOf($mc) : null;
        if (! $c || $c->delete_status !== 'active') {
            return 'They are no longer in the CRM.';
        }
        $key = self::businessOf((string) $run->audience);
        if (($why = CrmContacts::whyNot($c, $key)) !== null) {
            return $why;
        }
        if (! in_array($key, $c->businessKeys(), true)) {
            return 'They are no longer a contact of ' . Crm::companyName($key) . '.';
        }
        $values = self::values($c);
        if ($mc->data != $values) {
            $mc->data = $values;
            $mc->save();
        }

        return null;
    }

    /** A check step's CRM conditions (null: not one of them). */
    public static function met(MailFlowRun $run, MailFlowContact $mc, string $condition, Carbon $since): ?bool
    {
        if ($condition === 'replied') {
            if (! Schema::hasTable('outreach_inbound_messages')) {
                return false;
            }

            return OutreachInboundMessage::query()->where('direction', OutreachInboundMessage::DIRECTION_INBOUND)->where('isBounce', false)
                ->whereRaw('LOWER(senderEmail) = ?', [mb_strtolower((string) $mc->email)])
                ->where('receivedAt', '>', $since)->exists();
        }
        if ($condition === 'live') {
            $c = self::crmContactOf($mc);

            return $c ? $c->isLive() : false;
        }

        return null;
    }

    /** Who a switched-on flow's trigger puts in now: [[mailflow contact, cycle, context], ...]. */
    public static function find(MailFlow $flow, array $d, Carbon $now, int $limit): array
    {
        $key = self::businessOf((string) $flow->audience);
        $trigger = (string) ($d['trigger'] ?? '');
        $since = ($flow->startedAt ?? $now)->copy();
        $back = $since->copy()->subDays(max(0, (int) ($d['backfillDays'] ?? 0)));
        $q = self::base($key);
        $cycle = fn ($c) => 'once';

        switch ($trigger) {
            case 'new_contact':
                $q->whereExists(fn ($s) => $s->selectRaw('1')->from('crm_contact_companies')->whereColumn('crm_contact_companies.contactId', 'crm_contacts.id')
                    ->where('businessKey', $key)->where('crm_contact_companies.created_at', '>=', $back));
                if (isset(self::SOURCES[(string) ($d['source'] ?? '')]) && (string) ($d['source'] ?? '') !== '') {
                    $q->where('source', (string) $d['source']);
                }
                self::notInFlow($q, $flow);
                break;
            case 'tagged':
                $tagId = (int) ($d['tagId'] ?? 0);
                if ($tagId <= 0) {
                    return [];
                }
                $q->join('crm_contact_tags', 'crm_contact_tags.contactId', '=', 'crm_contacts.id')->where('crm_contact_tags.tagId', $tagId)
                    ->where('crm_contact_tags.created_at', '>=', $back)
                    // not in since the tag was put on (a tag taken off and put on again later goes in again)
                    ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('mailflow_runs')->join('mailflow_contacts', 'mailflow_contacts.id', '=', 'mailflow_runs.contactId')
                        ->where('mailflow_runs.flowId', $flow->id)->whereColumn('mailflow_contacts.email', 'crm_contacts.email')
                        ->whereColumn('mailflow_runs.enteredAt', '>=', 'crm_contact_tags.created_at'))
                    ->select('crm_contacts.*', 'crm_contact_tags.id as tagLinkId');
                $cycle = fn ($c) => 'tag:' . $tagId . ':' . (int) $c->tagLinkId;
                break;
            case 'newsletter':
                if (! self::segment($q, $d)) {
                    return [];
                }
                if (empty($d['ongoing'])) {
                    // only the people in the group when the flow was switched on
                    $q->whereExists(fn ($s) => $s->selectRaw('1')->from('crm_contact_companies')->whereColumn('crm_contact_companies.contactId', 'crm_contacts.id')
                        ->where('businessKey', $key)->where('crm_contact_companies.created_at', '<=', $since));
                }
                self::notInFlow($q, $flow);
                break;
            default:
                return []; // manual: only the people put in from the CRM
        }

        $out = [];
        foreach ($q->orderBy('crm_contacts.id')->limit($limit)->get() as $c) {
            if (($mc = self::mailContact($c, (string) $flow->audience)) !== null) {
                $out[] = [$mc, $cycle($c), ['why' => self::TRIGGER_WHY[$trigger] ?? 'CRM']];
            }
        }

        return $out;
    }

    private const TRIGGER_WHY = ['new_contact' => 'New contact', 'tagged' => 'Got the tag', 'newsletter' => 'In the group'];

    /** How many the Start step would put in now (the editor). */
    public static function preview(string $audience, array $d, ?Carbon $since = null): ?int
    {
        try {
            $key = self::businessOf($audience);
            $q = self::base($key);
            $trigger = (string) ($d['trigger'] ?? '');
            if ($trigger === 'newsletter') {
                return self::segment($q, $d) ? $q->count() : 0;
            }
            if ($trigger === 'tagged') {
                $tagId = (int) ($d['tagId'] ?? 0);

                return $tagId > 0 ? $q->whereExists(fn ($s) => $s->selectRaw('1')->from('crm_contact_tags')->whereColumn('crm_contact_tags.contactId', 'crm_contacts.id')
                    ->where('tagId', $tagId))->count() : 0;
            }
            if ($trigger === 'manual') {
                return $q->count();
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    /** The company's contacts who can be emailed. */
    private static function base(string $key): Builder
    {
        return CrmQuery::canBeEmailed(CrmContact::query()->active())
            ->whereExists(fn ($s) => $s->selectRaw('1')->from('crm_contact_companies')->whereColumn('crm_contact_companies.contactId', 'crm_contacts.id')->where('businessKey', $key));
    }

    private static function notInFlow(Builder $q, MailFlow $flow): void
    {
        $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from('mailflow_runs')->join('mailflow_contacts', 'mailflow_contacts.id', '=', 'mailflow_runs.contactId')
            ->where('mailflow_runs.flowId', $flow->id)->whereColumn('mailflow_contacts.email', 'crm_contacts.email'));
    }

    /** A newsletter's group. False when the group needs a tag that is not picked. */
    private static function segment(Builder $q, array $d): bool
    {
        $segment = (string) ($d['segment'] ?? '');
        $tagId = (int) ($d['tagId'] ?? 0);
        $hasTag = fn ($id) => fn ($s) => $s->selectRaw('1')->from('crm_contact_tags')->whereColumn('crm_contact_tags.contactId', 'crm_contacts.id')->where('tagId', $id);
        switch ($segment) {
            case 'everyone':
                return true;
            case 'live':
                $q->whereIn('emailStatus', CrmContact::LIVE);

                return true;
            case 'replied':
                $q->where('emailStatus', 'replied');

                return true;
            case 'leads':
                $q->whereExists($hasTag((int) Crm::leadTag()->id));

                return true;
            case 'tag':
                if ($tagId <= 0) {
                    return false;
                }
                $q->whereExists($hasTag($tagId));

                return true;
        }

        return false;
    }

    // ==================== from the CRM ====================

    /**
     * Puts contacts into a CRM flow by hand. A contact not yet of the flow's company becomes one.
     *
     * @return array{put: int, already: int, skipped: array<string, int>, total: int}
     */
    public static function put(MailFlow $flow, iterable $contacts, ?int $by, string $byName = ''): array
    {
        $key = self::businessOf((string) $flow->audience);
        $out = ['put' => 0, 'already' => 0, 'skipped' => [], 'total' => 0];
        $cycle = 'manual:' . Carbon::now()->format('YmdHis');
        foreach ($contacts as $c) {
            $out['total']++;
            if (($why = CrmContacts::whyNot($c, $key)) !== null) {
                $out['skipped'][$why] = ($out['skipped'][$why] ?? 0) + 1;
                continue;
            }
            $mc = self::mailContact($c, (string) $flow->audience);
            if (! $mc || ! $mc->canEmail()) {
                $why = 'They cannot get this company\'s emails.';
                $out['skipped'][$why] = ($out['skipped'][$why] ?? 0) + 1;
                continue;
            }
            if (! MailFlows::start($flow, $mc, $cycle, ['why' => 'Put in from the CRM' . ($byName !== '' ? ' by ' . $byName : '')])) {
                $out['already']++;
                continue;
            }
            CrmContacts::addCompany($c, $key, 'flow', $by, 'put in its flow "' . $flow->name . '"');
            CrmContacts::log($c, 'flow', 'Put in the email flow "' . $flow->name . '" (' . Crm::companyName($key) . ')', null, ['flowId' => $flow->id], null, $by);
            $out['put']++;
        }

        return $out;
    }

    /**
     * One email to many people (the contacts list's "Email them"): a flow of its own (an email,
     * then the end), switched on, with them put in. It goes at the company's pace, inside its
     * sending hours and daily limit, with the unsubscribe link, opens and clicks counted.
     *
     * @return array{flow: MailFlow, put: int, already: int, skipped: array, total: int}
     */
    public static function broadcast(string $businessKey, string $subject, string $body, iterable $contacts, ?int $by, string $byName = '', bool $anyHour = false): array
    {
        $audience = self::audienceOf($businessKey);
        $graph = ['version' => 1, 'steps' => [
            ['id' => 'b1', 'kind' => 'start', 'data' => ['trigger' => 'manual', 'perDay' => 5000]],
            ['id' => 'b2', 'kind' => 'email', 'data' => ['mode' => 'write', 'subject' => $subject, 'body' => $body, 'instruction' => '', 'button' => '', 'buttonUrl' => '', 'anyHour' => $anyHour]],
            ['id' => 'b3', 'kind' => 'end', 'data' => ['outcome' => 'Sent']],
        ]];
        $g = MailFlowGraph::from($graph);
        $flow = MailFlow::create([
            'usersId' => $by, 'audience' => $audience, 'name' => mb_substr('Email: ' . $subject, 0, 160), 'trigger' => 'manual',
            'graph' => $g->toJson(), 'isOn' => true, 'startedAt' => Carbon::now(), 'delete_status' => 'active',
        ]);

        return ['flow' => $flow] + self::put($flow, $contacts, $by, $byName);
    }

    /** Stops the contact's runs in every CRM flow (Do not email, deleted, bounced). */
    public static function stopContact(CrmContact $c, string $why): int
    {
        if (! $c->email || ! MailFlows::installed()) {
            return 0;
        }
        $n = 0;
        foreach (MailFlowContact::where('email', mb_strtolower((string) $c->email))->where('audience', 'like', self::PREFIX . '%')->get() as $mc) {
            $n += MailFlows::stopPerson($mc, mb_substr($why, 0, 200));
        }

        return $n;
    }

    /** The CRM flows to put people in: each company's, with whether it is on and what it starts on. */
    public static function choices(): array
    {
        if (! MailFlows::installed()) {
            return [];
        }
        $out = [];
        $flows = MailFlow::active()->whereIn('audience', self::audiences())->orderByDesc('isOn')->orderBy('name')->get();
        foreach (Crm::companies() as $key => $company) {
            $audience = self::audienceOf($key);
            $sender = MailFlowSender::sender($audience);
            $out[] = [
                'key' => $key, 'name' => $company['name'], 'color' => $company['color'],
                'flowsUrl' => route(self::routes($audience) . '-flows'),
                'sender' => $sender['type'] ? $sender['label'] : null,
                'problem' => $sender['type'] ? null : $sender['problem'],
                'flows' => $flows->where('audience', $audience)->map(fn ($f) => [
                    'id' => $f->id, 'name' => $f->name, 'on' => (bool) $f->isOn,
                    'trigger' => self::audience($audience)['triggers'][$f->trigger] ?? $f->trigger,
                    'url' => route(self::routes($audience) . '-flow', ['id' => $f->id]),
                ])->values()->all(),
            ];
        }

        return $out;
    }

    /** The CRM's companies for the pills above their flows. */
    public static function nav(): array
    {
        $on = MailFlows::installed() ? MailFlow::active()->whereIn('audience', self::audiences())->where('isOn', true)
            ->selectRaw('audience, COUNT(*) n')->groupBy('audience')->pluck('n', 'audience') : collect();
        $out = [];
        foreach (Crm::companies() as $key => $c) {
            $audience = self::audienceOf($key);
            $out[] = ['key' => $audience, 'name' => $c['name'], 'url' => route(self::routes($audience) . '-flows'), 'on' => (int) ($on[$audience] ?? 0), 'color' => $c['color']];
        }

        return $out;
    }
}
