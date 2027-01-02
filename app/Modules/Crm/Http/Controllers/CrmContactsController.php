<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MailFlow;
use App\Models\MailFlowContact;
use App\Models\MailFlowRun;
use App\Modules\Crm\Models\CrmActivity;
use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmContactCompany;
use App\Modules\Crm\Models\CrmContactLead;
use App\Modules\Crm\Models\CrmContactTag;
use App\Modules\Crm\Models\CrmField;
use App\Modules\Crm\Models\CrmTag;
use App\Modules\Crm\Models\CrmView;
use App\Modules\Crm\Services\Crm;
use App\Modules\Crm\Services\CrmCollector;
use App\Modules\Crm\Services\CrmContacts;
use App\Modules\Crm\Services\CrmFlows;
use App\Modules\Crm\Services\CrmMail;
use App\Modules\Crm\Services\CrmQuery;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Services\MailFlows\MailFlows;
use App\Services\MailFlows\MailFlowSender;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * CRM > Contacts (2027-01-02): the list (filters, saved views, ticks and the bulk actions), a
 * contact's page (details, custom fields, companies, tags, notes, timeline, emails, flows),
 * one email by hand, putting people in a flow and one email to many. The data is the team's:
 * every change says who made it.
 */
class CrmContactsController extends Controller
{
    /** "All that match" in one bulk action, at most. */
    public const BULK_MAX = 10000;

    public const PER_PAGE = [25, 50, 100];

    private function json(bool $ok, string $message, array $data = [], int $code = 200)
    {
        return response()->json(['success' => $ok, 'message' => $message, 'data' => $data], $ok ? $code : ($code === 200 ? 422 : $code));
    }

    private function pending()
    {
        return view('crm::pending');
    }

    private function byName(): string
    {
        return (string) (Auth::user()->name ?? '');
    }

    /** The filters the page sent: a JSON string "f", or the array. */
    private function filters(Request $request): array
    {
        $f = $request->input('f', []);
        if (is_string($f)) {
            $f = json_decode($f, true) ?: [];
        }

        return CrmQuery::clean(is_array($f) ? $f : []);
    }

    /** The contacts a bulk action works on: the ticked ones, or all that match the filters. */
    private function targets(Request $request)
    {
        if ($request->boolean('all')) {
            return CrmQuery::build($this->filters($request))->orderBy('id');
        }
        $ids = array_values(array_filter(array_map('intval', (array) $request->input('ids', []))));

        return CrmContact::query()->active()->whereIn('id', $ids ?: [0])->orderBy('id');
    }

    private function contactOr404(Request $request): CrmContact
    {
        $c = CrmContact::query()->active()->where('id', (int) $request->input('id', $request->query('id')))->first();
        abort_unless($c, 404);

        return $c;
    }

    // ==================== the list ====================

    public function index(Request $request)
    {
        if (! Crm::installed()) {
            return $this->pending();
        }

        $companyCounts = CrmContactCompany::query()->join('crm_contacts', 'crm_contacts.id', '=', 'crm_contact_companies.contactId')
            ->where('crm_contacts.delete_status', 'active')->selectRaw('businessKey, COUNT(*) n')->groupBy('businessKey')->pluck('n', 'businessKey');
        $companies = collect(Crm::companies())->map(fn ($c) => ['key' => $c['key'], 'name' => $c['name'], 'color' => $c['color'], 'icon' => $c['icon'], 'count' => (int) ($companyCounts[$c['key']] ?? 0)])->values();

        $week = Carbon::now()->subDays(7);
        $tiles = [
            'total' => CrmContact::active()->count(),
            'live' => CrmContact::active()->whereIn('emailStatus', CrmContact::LIVE)->count(),
            'replied' => CrmContact::active()->where('emailStatus', 'replied')->count(),
            'canEmail' => CrmQuery::canBeEmailed(CrmContact::query()->active())->count(),
            'week' => CrmContact::active()->where('created_at', '>=', $week)->count(),
        ];

        // a link from elsewhere: ?company=anee&status=live&tag=3&q=...
        $start = array_filter([
            'companies' => $request->filled('company') ? [(string) $request->query('company')] : null,
            'statuses' => $request->filled('status') ? [(string) $request->query('status')] : null,
            'tags' => $request->filled('tag') ? [(int) $request->query('tag')] : null,
            'q' => $request->filled('q') ? (string) $request->query('q') : null,
        ]);

        return view('crm::contacts.index', [
            'companies' => $companies,
            'tags' => $this->tagList(),
            'fields' => Crm::fields()->map(fn ($f) => ['key' => $f->fieldKey, 'label' => $f->label, 'type' => $f->type, 'options' => (array) ($f->options ?? [])])->values(),
            'statuses' => CrmContact::STATUSES,
            'sources' => CrmContact::SOURCES,
            'standard' => collect(CrmContacts::STANDARD)->map(fn ($v, $k) => $v[0])->all(),
            'views' => CrmView::active()->orderBy('name')->get(['id', 'name', 'filters'])->map(fn ($v) => ['id' => $v->id, 'name' => $v->name, 'filters' => (array) $v->filters])->values(),
            'tiles' => $tiles,
            'start' => $start,
            'lastRun' => Crm::state('lastRun'),
            'collect' => Crm::settings()['collect'],
            'tokens' => Crm::tokens(),
            'perPage' => self::PER_PAGE,
        ]);
    }

    /** Tags with how many contacts have each. */
    private function tagList()
    {
        $counts = CrmContactTag::query()->join('crm_contacts', 'crm_contacts.id', '=', 'crm_contact_tags.contactId')
            ->where('crm_contacts.delete_status', 'active')->selectRaw('tagId, COUNT(*) n')->groupBy('tagId')->pluck('n', 'tagId');

        return CrmTag::active()->orderBy('tagOrder')->orderBy('name')->get()->map(fn ($t) => [
            'id' => $t->id, 'name' => $t->name, 'color' => $t->color ?: '#556ee6', 'key' => $t->tagKey, 'count' => (int) ($counts[$t->id] ?? 0),
        ])->values();
    }

    public function data(Request $request)
    {
        if (! Crm::installed()) {
            return $this->json(false, 'The CRM is not set up yet.', [], 503);
        }
        $f = $this->filters($request);
        $q = CrmQuery::build($f);
        $total = (clone $q)->count();
        $per = in_array((int) $request->query('per', 50), self::PER_PAGE, true) ? (int) $request->query('per', 50) : 50;
        $pages = max(1, (int) ceil($total / $per));
        $page = min($pages, max(1, (int) $request->query('page', 1)));
        $rows = CrmQuery::sorted($q, $f)->skip(($page - 1) * $per)->take($per)->get();

        $ids = $rows->pluck('id')->all();
        $companies = CrmContactCompany::whereIn('contactId', $ids ?: [0])->get(['contactId', 'businessKey'])->groupBy('contactId');
        $tags = CrmContactTag::whereIn('contactId', $ids ?: [0])->get(['contactId', 'tagId'])->groupBy('contactId');
        $emails = $rows->pluck('email')->filter()->map(fn ($e) => mb_strtolower($e))->values()->all();
        $blocked = [];
        $inFlows = [];
        if ($emails) {
            try {
                if (Schema::hasTable('outreach_suppressions')) {
                    $blocked = OutreachSuppression::query()->active()->blocking()->whereIn('email', $emails)->pluck('email')->map(fn ($e) => mb_strtolower($e))->flip()->all();
                }
            } catch (\Throwable $e) {
                $blocked = [];
            }
            if (MailFlows::installed()) {
                $inFlows = MailFlowRun::query()->join('mailflow_contacts', 'mailflow_contacts.id', '=', 'mailflow_runs.contactId')
                    ->where('mailflow_runs.status', 'active')->where('mailflow_contacts.audience', 'like', CrmFlows::PREFIX . '%')
                    ->whereIn('mailflow_contacts.email', $emails)->selectRaw('mailflow_contacts.email e, COUNT(*) n')->groupBy('mailflow_contacts.email')->pluck('n', 'e')->all();
            }
        }

        $canAll = CrmQuery::canBeEmailed(clone $q)->count();

        return $this->json(true, 'ok', [
            'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per, 'canEmail' => $canAll,
            'rows' => $rows->map(function (CrmContact $c) use ($companies, $tags, $blocked, $inFlows) {
                $email = mb_strtolower((string) $c->email);
                $why = ! $c->email ? 'No email' : ($c->doNotEmail ? 'Do not email' : ($c->emailStatus === 'bounced' ? 'Bounced' : (isset($blocked[$email]) ? 'Do-not-email list' : null)));

                return [
                    'id' => $c->id,
                    'name' => $c->name(),
                    'email' => $c->email,
                    'business' => $c->businessName,
                    'jobTitle' => $c->jobTitle,
                    'phone' => $c->phone,
                    'place' => trim(implode(', ', array_filter([$c->town, $c->province])), ', '),
                    'status' => $c->emailStatus ?: 'unknown',
                    'live' => $c->isLive(),
                    'cannot' => $why,
                    'companies' => ($companies[$c->id] ?? collect())->pluck('businessKey')->values(),
                    'tags' => ($tags[$c->id] ?? collect())->pluck('tagId')->map(fn ($v) => (int) $v)->values(),
                    'source' => $c->source,
                    'opens' => (int) $c->opens,
                    'replies' => (int) $c->replies,
                    'sent' => (int) $c->emailsSent,
                    'inFlows' => (int) ($inFlows[$email] ?? 0),
                    'fields' => (array) ($c->fields ?? []),
                    'active' => $c->lastActivityAt ? $c->lastActivityAt->timezone('Asia/Manila')->diffForHumans() : '',
                    'added' => $c->created_at ? $c->created_at->timezone('Asia/Manila')->format('M j, Y') : '',
                    'url' => route('crm.contact', ['id' => $c->id]),
                ];
            })->values(),
        ]);
    }

    // ==================== one contact ====================

    public function show(Request $request)
    {
        if (! Crm::installed()) {
            return $this->pending();
        }
        $c = $this->contactOr404($request);
        $leads = CrmContactLead::where('contactId', $c->id)->pluck('leadId')->all();
        $leadRows = [];
        if ($leads && Schema::hasTable('outreach_leads')) {
            $leadRows = \App\Modules\OutreachEngine\Models\OutreachLead::query()->whereIn('id', $leads)->where('delete_status', 'active')
                ->get(['id', 'businessName', 'email', 'outreachStatus', 'batchId', 'created_at'])
                ->map(fn ($l) => ['id' => $l->id, 'name' => $l->businessName ?: $l->email, 'status' => $l->outreachStatus,
                    'url' => Auth::id() ? route('outreach.leads.show', ['id' => $l->id]) : null,
                    'added' => optional($l->created_at)->format('M j, Y')])->values()->all();
        }

        return view('crm::contacts.show', [
            'c' => $c,
            'contact' => $this->contactData($c),
            'companies' => collect(Crm::companies())->map(fn ($x) => ['key' => $x['key'], 'name' => $x['name'], 'color' => $x['color'], 'icon' => $x['icon']])->values(),
            'tags' => $this->tagList(),
            'fields' => Crm::fields()->map(fn ($f) => ['key' => $f->fieldKey, 'label' => $f->label, 'type' => $f->type, 'options' => (array) ($f->options ?? []), 'help' => $f->help])->values(),
            'standard' => collect(CrmContacts::STANDARD)->map(fn ($v, $k) => ['key' => $k, 'label' => $v[0], 'max' => $v[1]])->values(),
            'statuses' => CrmContact::STATUSES,
            'sources' => CrmContact::SOURCES,
            'leads' => $leadRows,
            'runs' => $this->runsOf($c),
            'tokens' => Crm::tokens(),
        ]);
    }

    /** The contact as its page and the list's modals use it. */
    private function contactData(CrmContact $c): array
    {
        $companies = CrmContactCompany::where('contactId', $c->id)->orderBy('id')->get(['businessKey', 'source', 'created_at']);
        $tz = 'Asia/Manila';
        $fmt = fn ($d) => $d ? $d->timezone($tz)->format('M j, Y g:i A') : null;

        return [
            'id' => $c->id,
            'name' => $c->name(),
            'label' => $c->label(),
            'details' => collect(array_keys(CrmContacts::STANDARD))->mapWithKeys(fn ($k) => [$k => (string) $c->{$k}])->all(),
            'fields' => (object) ((array) ($c->fields ?? [])),
            'companies' => $companies->map(fn ($x) => ['key' => $x->businessKey, 'source' => $x->source, 'since' => $x->created_at ? $x->created_at->timezone($tz)->format('M j, Y') : ''])->values(),
            'tags' => $c->tagIds(),
            'status' => $c->emailStatus ?: 'unknown',
            'statusAt' => $fmt($c->emailStatusAt),
            'live' => $c->isLive(),
            'cannot' => CrmContacts::whyNot($c),
            'doNotEmail' => (bool) $c->doNotEmail,
            'doNotEmailWhy' => $c->doNotEmailWhy,
            'source' => $c->source,
            'opens' => (int) $c->opens,
            'replies' => (int) $c->replies,
            'sent' => (int) $c->emailsSent,
            'firstOpenedAt' => $fmt($c->firstOpenedAt),
            'lastOpenedAt' => $fmt($c->lastOpenedAt),
            'lastRepliedAt' => $fmt($c->lastRepliedAt),
            'lastEmailedAt' => $fmt($c->lastEmailedAt),
            'bouncedAt' => $fmt($c->bouncedAt),
            'added' => $fmt($c->created_at),
            'active' => $c->lastActivityAt ? $c->lastActivityAt->timezone($tz)->diffForHumans() : null,
        ];
    }

    /** The contact's runs in the CRM's flows. */
    private function runsOf(CrmContact $c): array
    {
        if (! $c->email || ! MailFlows::installed()) {
            return [];
        }
        $mcs = MailFlowContact::where('email', mb_strtolower((string) $c->email))->where('audience', 'like', CrmFlows::PREFIX . '%')->get(['id', 'audience', 'unsubscribedAt']);
        if ($mcs->isEmpty()) {
            return [];
        }
        $runs = MailFlowRun::whereIn('contactId', $mcs->pluck('id'))->orderByDesc('id')->limit(50)->get();
        $flows = MailFlow::whereIn('id', $runs->pluck('flowId')->unique())->get(['id', 'name', 'audience', 'isOn'])->keyBy('id');

        return $runs->map(function ($r) use ($flows) {
            $f = $flows[$r->flowId] ?? null;
            $aud = $f ? (string) $f->audience : (string) $r->audience;

            return [
                'id' => $r->id, 'flow' => $f ? $f->name : 'A deleted flow', 'flowOn' => $f ? (bool) $f->isOn : false,
                'company' => CrmFlows::is($aud) ? Crm::companyName(CrmFlows::businessOf($aud)) : $aud,
                'status' => (string) $r->status, 'ended' => (string) ($r->outcome ?? ''),
                'started' => ($r->enteredAt ?: $r->created_at) ? ($r->enteredAt ?: $r->created_at)->timezone('Asia/Manila')->format('M j, Y') : '',
                'url' => $f && CrmFlows::is($aud) ? route(CrmFlows::routes($aud) . '-flow', ['id' => $f->id]) : null,
                'stopUrl' => $f && CrmFlows::is($aud) ? route(CrmFlows::routes($aud) . '-run-stop') : null,
            ];
        })->values()->all();
    }

    public function save(Request $request)
    {
        if (! Crm::installed()) {
            return $this->json(false, 'The CRM is not set up yet.', [], 503);
        }
        $contact = null;
        if ((int) $request->input('id') > 0) {
            $contact = $this->contactOr404($request);
        }
        $data = [];
        foreach (array_keys(CrmContacts::STANDARD) as $k) {
            if ($request->has($k)) {
                $data[$k] = (string) $request->input($k, '');
            }
        }
        if ($request->has('fields')) {
            $fields = $request->input('fields');
            $data['fields'] = is_string($fields) ? (json_decode($fields, true) ?: []) : (array) $fields;
        }
        if ($request->has('companies')) {
            $data['companies'] = array_values(array_filter((array) $request->input('companies', []), fn ($k) => Crm::company((string) $k) !== null));
        }
        if ($request->has('tags')) {
            $data['tags'] = array_values(array_filter(array_map('intval', (array) $request->input('tags', []))));
        }

        $emailBefore = $contact ? (string) $contact->email : '';
        [$saved, $errors] = CrmContacts::save($data, $contact, Auth::id());
        if (! $saved) {
            return $this->json(false, reset($errors) ?: 'Not saved.', ['errors' => $errors]);
        }
        if ((string) $saved->email !== $emailBefore && $saved->email) {
            try {
                CrmCollector::refresh($saved);
            } catch (\Throwable $e) {
                // brought up to date by the next crm:collect
            }
        }

        return $this->json(true, $contact ? 'Saved.' : 'Added ' . $saved->label() . '.', ['id' => $saved->id, 'url' => route('crm.contact', ['id' => $saved->id]), 'contact' => $this->contactData($saved->fresh())]);
    }

    public function destroy(Request $request)
    {
        $c = $this->contactOr404($request);
        CrmContacts::delete($c, Auth::id());

        return $this->json(true, 'Deleted ' . $c->label() . '.');
    }

    public function refresh(Request $request)
    {
        $c = $this->contactOr404($request);
        CrmCollector::refresh($c);

        return $this->json(true, 'Brought up to date from Lead Finder.', ['contact' => $this->contactData($c->fresh())]);
    }

    // ==================== bulk ====================

    public const BULK = ['tag_add', 'tag_remove', 'company_add', 'company_remove', 'field_set', 'donotemail', 'allow', 'delete'];

    public function bulk(Request $request)
    {
        if (! Crm::installed()) {
            return $this->json(false, 'The CRM is not set up yet.', [], 503);
        }
        $action = (string) $request->input('action');
        if (! in_array($action, self::BULK, true)) {
            return $this->json(false, 'Pick what to do.');
        }
        $by = Auth::id();
        $tag = null;
        $business = null;
        $field = null;
        $value = null;
        if (in_array($action, ['tag_add', 'tag_remove'], true)) {
            $tag = CrmTag::active()->find((int) $request->input('tagId'));
            if (! $tag && $action === 'tag_add' && trim((string) $request->input('newTag')) !== '') {
                $name = mb_substr(trim((string) $request->input('newTag')), 0, 60);
                $tag = CrmTag::active()->where('name', $name)->first() ?: CrmTag::create(['name' => $name, 'color' => CrmTag::COLORS[CrmTag::count() % count(CrmTag::COLORS)],
                    'tagOrder' => (int) CrmTag::max('tagOrder') + 1, 'createdBy' => $by, 'delete_status' => 'active']);
            }
            if (! $tag) {
                return $this->json(false, 'Pick the tag.');
            }
        }
        if (in_array($action, ['company_add', 'company_remove'], true)) {
            $business = (string) $request->input('business');
            if (! Crm::company($business)) {
                return $this->json(false, 'Pick the company.');
            }
        }
        if ($action === 'field_set') {
            $key = (string) $request->input('field');
            if (isset(CrmContacts::STANDARD[$key]) && $key !== 'email') {
                $field = $key;
            } elseif (str_starts_with($key, 'fields.') && CrmField::active()->where('fieldKey', substr($key, 7))->exists()) {
                $field = $key;
            } else {
                return $this->json(false, 'Pick the field.');
            }
            $value = (string) $request->input('value', '');
        }

        $q = $this->targets($request);
        $count = (clone $q)->count();
        if ($count === 0) {
            return $this->json(false, 'No contacts are picked.');
        }
        if ($count > self::BULK_MAX) {
            return $this->json(false, number_format($count) . ' contacts match: one action does ' . number_format(self::BULK_MAX) . ' at most. Narrow the filters.');
        }

        $changed = 0;
        $problems = [];
        $q->chunkById(200, function ($contacts) use ($action, $tag, $business, $field, $value, $by, $request, &$changed, &$problems) {
            foreach ($contacts as $c) {
                switch ($action) {
                    case 'tag_add':
                        $changed += (int) CrmContacts::addTag($c, (int) $tag->id, 'manual', $by);
                        break;
                    case 'tag_remove':
                        $changed += (int) CrmContacts::removeTag($c, (int) $tag->id, $by);
                        break;
                    case 'company_add':
                        $changed += (int) CrmContacts::addCompany($c, $business, 'manual', $by);
                        break;
                    case 'company_remove':
                        $changed += (int) CrmContacts::removeCompany($c, $business, $by);
                        break;
                    case 'field_set':
                        $data = str_starts_with($field, 'fields.')
                            ? ['fields' => array_merge((array) ($c->fields ?? []), [substr($field, 7) => $value])]
                            : [$field => $value];
                        [$saved, $errors] = CrmContacts::save($data, $c, $by);
                        if ($saved) {
                            $changed++;
                        } else {
                            $problems[reset($errors) ?: 'Not saved.'] = ($problems[reset($errors) ?: 'Not saved.'] ?? 0) + 1;
                        }
                        break;
                    case 'donotemail':
                        if (! $c->doNotEmail) {
                            CrmContacts::setDoNotEmail($c, true, (string) $request->input('why', ''), $by);
                            $changed++;
                        }
                        break;
                    case 'allow':
                        if ($c->doNotEmail) {
                            CrmContacts::setDoNotEmail($c, false, null, $by);
                            $changed++;
                        }
                        break;
                    case 'delete':
                        CrmContacts::delete($c, $by);
                        $changed++;
                        break;
                }
            }
        });

        $what = [
            'tag_add' => 'got the tag "' . ($tag->name ?? '') . '"',
            'tag_remove' => 'lost the tag "' . ($tag->name ?? '') . '"',
            'company_add' => 'are now ' . Crm::companyName((string) $business) . '\'s',
            'company_remove' => 'are no longer ' . Crm::companyName((string) $business) . '\'s',
            'field_set' => 'were changed',
            'donotemail' => 'are marked "Do not email"',
            'allow' => 'can be emailed again',
            'delete' => 'were deleted',
        ][$action];
        $msg = $changed . ' of ' . $count . ' ' . ($count === 1 ? 'contact' : 'contacts') . ' ' . $what . '.';
        foreach ($problems as $why => $n) {
            $msg .= ' ' . $n . ' not: ' . $why;
        }

        return $this->json(true, $msg, ['changed' => $changed, 'count' => $count,
            'tag' => $tag ? ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color ?: '#556ee6', 'key' => $tag->tagKey, 'count' => 0] : null]);
    }

    // ==================== timeline and notes ====================

    public function timeline(Request $request)
    {
        $c = $this->contactOr404($request);
        $page = max(1, (int) $request->query('page', 1));
        $q = CrmActivity::active()->where('contactId', $c->id);
        if (($type = (string) $request->query('type', '')) !== '') {
            $q->where('type', $type);
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('happenedAt')->orderByDesc('id')->skip(($page - 1) * 30)->take(30)->get();
        $users = \App\Models\User::whereIn('id', $rows->pluck('usersId')->filter()->unique())->pluck('name', 'id');

        return $this->json(true, 'ok', ['total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / 30)), 'items' => $rows->map(fn ($a) => [
            'id' => $a->id, 'type' => $a->type, 'title' => $a->title, 'body' => $a->body, 'by' => $a->usersId ? ($users[$a->usersId] ?? 'Someone') : null,
            'at' => $a->happenedAt ? $a->happenedAt->timezone('Asia/Manila')->format('M j, Y g:i A') : '',
            'ago' => $a->happenedAt ? $a->happenedAt->timezone('Asia/Manila')->diffForHumans() : '',
            'canDelete' => $a->type === 'note',
        ])->values()]);
    }

    public function note(Request $request)
    {
        $c = $this->contactOr404($request);
        $body = trim((string) $request->input('body', ''));
        if ($body === '') {
            return $this->json(false, 'Write the note.');
        }
        if (mb_strlen($body) > 5000) {
            return $this->json(false, 'A note can be 5,000 characters at most.');
        }
        CrmContacts::log($c, 'note', 'Note', $body, null, null, Auth::id());

        return $this->json(true, 'Note added.');
    }

    public function noteDelete(Request $request)
    {
        $a = CrmActivity::active()->where('id', (int) $request->input('noteId'))->where('type', 'note')->first();
        if (! $a || ! CrmContact::active()->whereKey($a->contactId)->exists()) {
            return $this->json(false, 'That note was not found.', [], 404);
        }
        $a->update(['delete_status' => 'deleted']);

        return $this->json(true, 'Note deleted.');
    }

    // ==================== email ====================

    public function emailInfo(Request $request)
    {
        $c = $this->contactOr404($request);
        $boxes = CrmMail::mailboxes($c);
        $why = [];
        foreach ($boxes as $b) {
            $why[$b['business']] = CrmContacts::whyNot($c, $b['business']);
        }

        return $this->json(true, 'ok', [
            'mailboxes' => $boxes,
            'default' => CrmMail::defaultBusiness($boxes),
            'cannot' => $why,
            'history' => CrmMail::historyOf($c),
            'tokens' => Crm::tokens(),
            'email' => $c->email,
            'name' => $c->label(),
        ]);
    }

    public function email(Request $request)
    {
        $c = $this->contactOr404($request);
        $r = CrmMail::send($c, (string) $request->input('business', ''), (string) $request->input('subject', ''), (string) $request->input('body', ''),
            (string) $request->input('cc', ''), Auth::id());

        return $this->json($r['ok'], $r['message'], ['conversationUrl' => $r['conversationUrl'], 'contact' => $r['ok'] ? $this->contactData($c->fresh()) : null]);
    }

    // ==================== flows ====================

    /** CRM > Email flows: the first company's flows. */
    public function flows()
    {
        $first = array_key_first(Crm::companies());
        abort_unless($first, 404);

        return redirect()->route(CrmFlows::routes(CrmFlows::audienceOf($first)) . '-flows');
    }

    public function flowOptions()
    {
        return $this->json(true, 'ok', ['companies' => CrmFlows::choices(), 'installed' => MailFlows::installed()]);
    }

    public function flowPut(Request $request)
    {
        if (! MailFlows::installed()) {
            return $this->json(false, 'The Email flows are not set up yet.', [], 503);
        }
        $flow = MailFlow::active()->where('id', (int) $request->input('flowId'))->first();
        if (! $flow || ! CrmFlows::is((string) $flow->audience)) {
            return $this->json(false, 'Pick one of the CRM\'s flows.');
        }
        $q = $this->targets($request);
        $count = (clone $q)->count();
        if ($count === 0) {
            return $this->json(false, 'No contacts are picked.');
        }
        if ($count > self::BULK_MAX) {
            return $this->json(false, number_format($count) . ' contacts match: put in ' . number_format(self::BULK_MAX) . ' at most at once. Narrow the filters.');
        }
        $r = ['put' => 0, 'already' => 0, 'skipped' => [], 'total' => 0];
        $q->chunkById(200, function ($contacts) use ($flow, &$r) {
            $one = CrmFlows::put($flow, $contacts, Auth::id(), $this->byName());
            $r['put'] += $one['put'];
            $r['already'] += $one['already'];
            $r['total'] += $one['total'];
            foreach ($one['skipped'] as $why => $n) {
                $r['skipped'][$why] = ($r['skipped'][$why] ?? 0) + $n;
            }
        });

        return $this->json(true, $this->putMessage($r, $flow), $r + ['flowUrl' => route(CrmFlows::routes((string) $flow->audience) . '-flow', ['id' => $flow->id])]);
    }

    private function putMessage(array $r, MailFlow $flow): string
    {
        $msg = $r['put'] . ' of ' . $r['total'] . ' put in "' . $flow->name . '".';
        if ($r['already']) {
            $msg .= ' ' . $r['already'] . ' were in it already.';
        }
        foreach ($r['skipped'] as $why => $n) {
            $msg .= ' ' . $n . ' left out: ' . rtrim($why, '.') . '.';
        }
        if ($r['put'] && ! $flow->isOn) {
            $msg .= ' The flow is switched off: they wait until you switch it on.';
        }

        return $msg;
    }

    /** "Email them": one email to the ticked contacts (or all that match), as a flow of its own. */
    public function emailMany(Request $request)
    {
        if (! MailFlows::installed()) {
            return $this->json(false, 'The Email flows are not set up yet.', [], 503);
        }
        $business = (string) $request->input('business', '');
        if (! Crm::company($business)) {
            return $this->json(false, 'Pick the company the email is from.');
        }
        $subject = trim((string) $request->input('subject', ''));
        $body = trim((string) $request->input('body', ''));
        if ($subject === '' || $body === '') {
            return $this->json(false, 'Write a subject and the email.');
        }
        if (mb_strlen($subject) > 250 || mb_strlen($body) > 20000) {
            return $this->json(false, 'The subject can be 250 characters and the email 20,000 at most.');
        }
        if ($unknown = CrmMail::unknownTokens($subject . "\n" . $body)) {
            return $this->json(false, 'These merge fields are not known: ' . implode(', ', $unknown) . '. Take them out, or add the field in CRM > Fields & tags.');
        }
        $audience = CrmFlows::audienceOf($business);
        $sender = MailFlowSender::sender($audience);
        if (! $sender['type']) {
            return $this->json(false, 'Nothing can send ' . Crm::companyName($business) . '\'s emails yet: ' . $sender['problem']);
        }
        $q = $this->targets($request);
        $count = (clone $q)->count();
        if ($count === 0) {
            return $this->json(false, 'No contacts are picked.');
        }
        if ($count > self::BULK_MAX) {
            return $this->json(false, number_format($count) . ' contacts match: one email goes to ' . number_format(self::BULK_MAX) . ' at most. Narrow the filters.');
        }

        $contacts = $q->get();
        $r = CrmFlows::broadcast($business, $subject, $body, $contacts, Auth::id(), $this->byName(), $request->boolean('anyHour'));
        $flow = $r['flow'];
        unset($r['flow']);
        $s = MailFlows::settings($audience);
        $msg = $this->putMessage($r, $flow);
        if ($r['put']) {
            $msg .= ' It goes from ' . $sender['label'] . ', up to ' . (int) $s['dailyCap'] . ' a day' . ($request->boolean('anyHour') ? '' : ', inside ' . Crm::companyName($business) . '\'s sending hours') . '.';
        }

        return $this->json(true, $msg, $r + ['flowUrl' => route(CrmFlows::routes($audience) . '-flow', ['id' => $flow->id])]);
    }

    // ==================== saved views ====================

    public function viewSave(Request $request)
    {
        $name = mb_substr(trim((string) $request->input('name', '')), 0, 80);
        if ($name === '') {
            return $this->json(false, 'Name the view.');
        }
        $f = $this->filters($request);
        unset($f['ids']);
        $view = CrmView::active()->where('name', $name)->first();
        if ($view) {
            $view->update(['filters' => $f]);
        } else {
            $view = CrmView::create(['name' => $name, 'filters' => $f, 'createdBy' => Auth::id(), 'delete_status' => 'active']);
        }

        return $this->json(true, 'Saved the view "' . $name . '".', ['view' => ['id' => $view->id, 'name' => $view->name, 'filters' => (array) $view->filters]]);
    }

    public function viewDelete(Request $request)
    {
        $view = CrmView::active()->find((int) $request->input('viewId'));
        if (! $view) {
            return $this->json(false, 'That view was not found.', [], 404);
        }
        $view->update(['delete_status' => 'deleted']);

        return $this->json(true, 'Deleted the view "' . $view->name . '".');
    }
}
