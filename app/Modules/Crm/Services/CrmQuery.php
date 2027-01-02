<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\CrmContact;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The contacts list's filters, as one query (the list, "all that match" in the bulk actions,
 * the CSV export and the flows' groups use the same one).
 *
 * Filters (all optional):
 *   q          words in the name, email, business, phone, town or province
 *   companies  business keys (any of them); "none" = in no company
 *   tags       tag ids, tagMode any (default) | all | none
 *   statuses   email statuses (CrmContact::STATUSES); "live" = replied, clicked or opened
 *   sources    leadfinder | manual | import
 *   canEmail   yes | no
 *   inFlow     yes | no (in a CRM flow now)
 *   addedFrom / addedTo, activeFrom / activeTo   dates (Y-m-d, Manila)
 *   conditions [{field, op, value}]: field = a standard detail or "fields.<key>";
 *              op is | isnot | contains | notcontains | empty | notempty | gt | lt
 *   ids        only these contacts
 *   sort       activity (default) | added | name | email | business | status; dir asc | desc
 */
class CrmQuery
{
    public const OPS = ['is', 'isnot', 'contains', 'notcontains', 'empty', 'notempty', 'gt', 'lt'];

    public const SORTS = ['activity' => 'lastActivityAt', 'added' => 'created_at', 'name' => 'firstName', 'email' => 'email', 'business' => 'businessName', 'status' => 'emailStatus'];

    public static function build(array $f): Builder
    {
        $q = CrmContact::query()->active();

        if (($words = trim((string) ($f['q'] ?? ''))) !== '') {
            foreach (array_slice(preg_split('/\s+/u', $words), 0, 5) as $w) {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $w) . '%';
                $q->where(function ($or) use ($like) {
                    foreach (['email', 'firstName', 'lastName', 'businessName', 'phone', 'town', 'province', 'jobTitle'] as $col) {
                        $or->orWhere($col, 'like', $like);
                    }
                });
            }
        }

        $companies = array_values(array_filter(array_map('strval', (array) ($f['companies'] ?? []))));
        if ($companies) {
            $none = in_array('none', $companies, true);
            $keys = array_values(array_diff($companies, ['none']));
            $q->where(function ($w) use ($keys, $none) {
                if ($keys) {
                    $w->whereExists(fn ($s) => $s->selectRaw('1')->from('crm_contact_companies')
                        ->whereColumn('crm_contact_companies.contactId', 'crm_contacts.id')->whereIn('businessKey', $keys));
                }
                if ($none) {
                    $w->orWhereNotExists(fn ($s) => $s->selectRaw('1')->from('crm_contact_companies')->whereColumn('crm_contact_companies.contactId', 'crm_contacts.id'));
                }
            });
        }

        $tags = array_values(array_filter(array_map('intval', (array) ($f['tags'] ?? []))));
        if ($tags) {
            $mode = in_array($f['tagMode'] ?? 'any', ['any', 'all', 'none'], true) ? ($f['tagMode'] ?? 'any') : 'any';
            $has = fn ($ids) => fn ($s) => $s->selectRaw('1')->from('crm_contact_tags')->whereColumn('crm_contact_tags.contactId', 'crm_contacts.id')->whereIn('tagId', $ids);
            if ($mode === 'all') {
                foreach ($tags as $id) {
                    $q->whereExists($has([$id]));
                }
            } elseif ($mode === 'none') {
                $q->whereNotExists($has($tags));
            } else {
                $q->whereExists($has($tags));
            }
        }

        $statuses = array_values(array_filter(array_map('strval', (array) ($f['statuses'] ?? []))));
        if ($statuses) {
            if (in_array('live', $statuses, true)) {
                $statuses = array_merge($statuses, CrmContact::LIVE);
            }
            $q->whereIn('emailStatus', array_values(array_intersect(array_unique($statuses), array_keys(CrmContact::STATUSES))) ?: ['-']);
        }

        $sources = array_values(array_intersect(array_map('strval', (array) ($f['sources'] ?? [])), array_keys(CrmContact::SOURCES)));
        if ($sources) {
            $q->whereIn('source', $sources);
        }

        $can = (string) ($f['canEmail'] ?? '');
        if ($can === 'yes') {
            self::canBeEmailed($q);
        } elseif ($can === 'no') {
            $q->whereNotIn('id', self::canBeEmailed(CrmContact::query()->active())->select('id'));
        }

        $inFlow = (string) ($f['inFlow'] ?? '');
        if (in_array($inFlow, ['yes', 'no'], true) && Schema::hasTable('mailflow_runs')) {
            $sub = fn ($s) => $s->selectRaw('1')->from('mailflow_runs')->join('mailflow_contacts', 'mailflow_contacts.id', '=', 'mailflow_runs.contactId')
                ->where('mailflow_runs.status', 'active')->where('mailflow_contacts.audience', 'like', CrmFlows::PREFIX . '%')
                ->whereColumn('mailflow_contacts.email', 'crm_contacts.email');
            $inFlow === 'yes' ? $q->whereExists($sub) : $q->whereNotExists($sub);
        }

        foreach (['added' => 'created_at', 'active' => 'lastActivityAt'] as $name => $col) {
            if (($d = self::date($f[$name . 'From'] ?? null)) !== null) {
                $q->where($col, '>=', $d->copy()->startOfDay());
            }
            if (($d = self::date($f[$name . 'To'] ?? null)) !== null) {
                $q->where($col, '<=', $d->copy()->endOfDay());
            }
        }

        foreach (array_slice((array) ($f['conditions'] ?? []), 0, 10) as $c) {
            self::condition($q, (array) $c);
        }

        $ids = array_values(array_filter(array_map('intval', (array) ($f['ids'] ?? []))));
        if ($ids) {
            $q->whereIn('id', $ids);
        }

        return $q;
    }

    /** The list's order. */
    public static function sorted(Builder $q, array $f): Builder
    {
        $sort = array_key_exists((string) ($f['sort'] ?? ''), self::SORTS) ? (string) $f['sort'] : 'activity';
        $dir = ($f['dir'] ?? '') === 'asc' ? 'asc' : 'desc';
        if ($sort === 'status') {
            $case = 'CASE emailStatus';
            foreach (CrmContact::RANK as $status => $rank) {
                $case .= " WHEN '" . $status . "' THEN " . (int) $rank;
            }
            $q->orderByRaw($case . ' ELSE 0 END ' . $dir);
        } elseif ($sort === 'name') {
            $q->orderByRaw('COALESCE(NULLIF(firstName, \'\'), NULLIF(businessName, \'\'), email) ' . $dir);
        } else {
            $col = self::SORTS[$sort];
            // nulls last either way
            $q->orderByRaw('CASE WHEN ' . $col . ' IS NULL THEN 1 ELSE 0 END')->orderBy($col, $dir);
        }

        return $q->orderBy('id', 'desc');
    }

    /** Only contacts who can get an email: an address, not "Do not email", not bounced, not on Lead Finder's do-not-email list. */
    public static function canBeEmailed(Builder $q): Builder
    {
        $q->whereNotNull('email')->where('email', '!=', '')->where('doNotEmail', false)->where('emailStatus', '!=', 'bounced');
        if (Schema::hasTable('outreach_suppressions')) {
            $q->whereNotExists(function ($s) {
                $s->selectRaw('1')->from('outreach_suppressions')->where('outreach_suppressions.delete_status', 'active')
                    ->where(fn ($b) => $b->where('reason', '!=', OutreachSuppression::REASON_BOUNCED)->orWhere('bounceType', '!=', OutreachSuppression::BOUNCE_SOFT));
                DB::connection()->getDriverName() === 'mysql'
                    ? $s->whereColumn('outreach_suppressions.email', 'crm_contacts.email')
                    : $s->whereRaw('LOWER(outreach_suppressions.email) = crm_contacts.email');
            });
        }

        return $q;
    }

    private static function condition(Builder $q, array $c): void
    {
        $field = (string) ($c['field'] ?? '');
        $op = in_array($c['op'] ?? '', self::OPS, true) ? (string) $c['op'] : '';
        $value = trim((string) ($c['value'] ?? ''));
        if ($op === '') {
            return;
        }
        if (str_starts_with($field, 'fields.')) {
            $key = substr($field, 7);
            if (! preg_match('/^[a-z][a-z_]{0,39}$/', $key)) {
                return;
            }
            $col = 'fields->' . $key;
        } elseif (array_key_exists($field, CrmContacts::STANDARD)) {
            $col = $field;
        } else {
            return;
        }
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value) . '%';
        switch ($op) {
            case 'is':
                $q->where($col, $value);
                break;
            case 'isnot':
                $q->where(fn ($w) => $w->whereNull($col)->orWhere($col, '!=', $value));
                break;
            case 'contains':
                $q->where($col, 'like', $like);
                break;
            case 'notcontains':
                $q->where(fn ($w) => $w->whereNull($col)->orWhere($col, 'not like', $like));
                break;
            case 'empty':
                $q->where(fn ($w) => $w->whereNull($col)->orWhere($col, ''));
                break;
            case 'notempty':
                $q->whereNotNull($col)->where($col, '!=', '');
                break;
            case 'gt':
            case 'lt':
                if ($value === '') {
                    return;
                }
                $num = is_numeric($value);
                $cmp = $op === 'gt' ? '>' : '<';
                if ($num && str_starts_with($col, 'fields->')) {
                    $q->whereRaw('CAST(' . self::jsonPath($key) . ' AS DECIMAL(20,4)) ' . $cmp . ' ?', [(float) $value]);
                } else {
                    $q->where($col, $cmp, $value);
                }
                break;
        }
    }

    /** A custom field's value as SQL (for a number comparison). */
    private static function jsonPath(string $key): string
    {
        return DB::connection()->getDriverName() === 'mysql'
            ? "JSON_UNQUOTE(JSON_EXTRACT(fields, '$.\"" . $key . "\"'))"
            : "json_extract(fields, '$.\"" . $key . "\"')";
    }

    private static function date($v): ?Carbon
    {
        $v = trim((string) $v);
        if ($v === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        try {
            return Carbon::parse($v, 'Asia/Manila');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** The filters as the page sent them, cleaned (for saved views and "all that match"). */
    public static function clean(array $f): array
    {
        $out = [];
        foreach (['q', 'tagMode', 'canEmail', 'inFlow', 'addedFrom', 'addedTo', 'activeFrom', 'activeTo', 'sort', 'dir'] as $k) {
            if (isset($f[$k]) && is_scalar($f[$k]) && trim((string) $f[$k]) !== '') {
                $out[$k] = mb_substr(trim((string) $f[$k]), 0, 200);
            }
        }
        foreach (['companies', 'statuses', 'sources'] as $k) {
            if (! empty($f[$k])) {
                $out[$k] = array_values(array_slice(array_map(fn ($v) => mb_substr((string) $v, 0, 40), (array) $f[$k]), 0, 30));
            }
        }
        if (! empty($f['tags'])) {
            $out['tags'] = array_values(array_slice(array_map('intval', (array) $f['tags']), 0, 50));
        }
        if (! empty($f['conditions'])) {
            $out['conditions'] = array_values(array_map(fn ($c) => [
                'field' => mb_substr((string) ($c['field'] ?? ''), 0, 60), 'op' => (string) ($c['op'] ?? ''), 'value' => mb_substr((string) ($c['value'] ?? ''), 0, 200),
            ], array_slice((array) $f['conditions'], 0, 10)));
        }

        return $out;
    }
}
