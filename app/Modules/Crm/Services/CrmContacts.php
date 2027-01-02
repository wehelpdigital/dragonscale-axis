<?php

namespace App\Modules\Crm\Services;

use App\Models\MailFlowContact;
use App\Modules\Crm\Models\CrmActivity;
use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmContactCompany;
use App\Modules\Crm\Models\CrmContactTag;
use App\Modules\Crm\Models\CrmField;
use App\Modules\Crm\Models\CrmTag;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Making and changing contacts: their details and custom fields, their companies and tags,
 * "Do not email", deleting, and the timeline (crm_activities). Every change says who made it.
 */
class CrmContacts
{
    /** The details every contact has: column => [label, max length]. */
    public const STANDARD = [
        'email' => ['Email', 191],
        'firstName' => ['First name', 80],
        'lastName' => ['Last name', 80],
        'businessName' => ['Business', 191],
        'jobTitle' => ['Job title', 120],
        'phone' => ['Phone', 60],
        'website' => ['Website', 255],
        'address' => ['Address', 255],
        'town' => ['Town', 120],
        'province' => ['Province', 120],
        'country' => ['Country', 80],
        'category' => ['Kind of business', 120],
    ];

    // ==================== details ====================

    /**
     * Makes a contact, or changes one. $data has the STANDARD columns (those present are set),
     * 'fields' (custom field values by key; those present are set), and optionally 'companies'
     * (business keys) and 'tags' (tag ids), which replace the contact's own when given.
     *
     * @return array{0: ?CrmContact, 1: array<string, string>} the contact, or the problems by field
     */
    public static function save(array $data, ?CrmContact $contact, ?int $by, string $source = CrmContact::SOURCE_MANUAL): array
    {
        $errors = [];
        $clean = [];
        foreach (self::STANDARD as $col => [$label, $max]) {
            if (! array_key_exists($col, $data)) {
                continue;
            }
            $v = trim(preg_replace('/\s+/u', ' ', (string) $data[$col]));
            if ($col === 'email') {
                $v = mb_strtolower($v);
                if ($v !== '' && ! filter_var($v, FILTER_VALIDATE_EMAIL)) {
                    $errors['email'] = 'That is not an email address.';
                }
            }
            if ($col === 'website' && $v !== '' && ! preg_match('#^https?://#i', $v)) {
                $v = 'https://' . $v;
            }
            if (mb_strlen($v) > $max) {
                $errors[$col] = $label . ' can be ' . $max . ' characters at most.';
            }
            $clean[$col] = $v !== '' ? $v : null;
        }

        $fields = null;
        if (array_key_exists('fields', $data)) {
            [$fields, $fieldErrors] = self::cleanFields((array) $data['fields'], (array) ($contact->fields ?? []));
            $errors += $fieldErrors;
        }

        $email = array_key_exists('email', $clean) ? $clean['email'] : ($contact->email ?? null);
        $revive = null;
        if ($email && ! isset($errors['email'])) {
            $other = CrmContact::where('email', $email)->when($contact, fn ($q) => $q->where('id', '!=', $contact->id))->first();
            if ($other && $other->delete_status === 'active') {
                $errors['email'] = $email . ' is already a contact (' . $other->label() . ').';
            } elseif ($other && ! $contact) {
                $revive = $other; // a deleted contact with this address comes back
            } elseif ($other) {
                $other->update(['email' => null]); // a deleted one gives its address up
            }
        }

        $after = array_merge($contact ? $contact->only(array_keys(self::STANDARD)) : [], $clean);
        if (! $errors && trim(implode('', array_map('strval', array_filter($after)))) === '') {
            $errors['email'] = 'Give at least an email, a name, a business or a phone.';
        }
        if ($errors) {
            return [null, $errors];
        }

        $now = Carbon::now();
        $isNew = ! $contact;
        $contact = $contact ?: $revive;
        $changes = [];
        DB::transaction(function () use (&$contact, $clean, $fields, $by, $source, $now, $revive, &$changes) {
            if (! $contact) {
                $contact = new CrmContact(['source' => $source, 'createdBy' => $by, 'usersId' => $by, 'emailStatus' => 'unknown', 'delete_status' => 'active']);
            } elseif ($revive) {
                $contact->delete_status = 'active';
            }
            foreach ($clean as $col => $v) {
                if ($contact->exists && (string) $contact->{$col} !== (string) $v) {
                    $changes[] = self::STANDARD[$col][0];
                }
                $contact->{$col} = $v;
            }
            if ($fields !== null) {
                $before = (array) ($contact->fields ?? []);
                if ($contact->exists) {
                    foreach ($fields as $k => $v) {
                        if (($before[$k] ?? null) !== $v) {
                            $changes[] = $k;
                        }
                    }
                }
                $contact->fields = $fields ?: null;
            }
            $contact->lastActivityAt = $now;
            $contact->save();
        });

        if (array_key_exists('companies', $data)) {
            self::setCompanies($contact, (array) $data['companies'], $source === CrmContact::SOURCE_IMPORT ? 'import' : 'manual', $by);
        }
        if (array_key_exists('tags', $data)) {
            self::setTags($contact, (array) $data['tags'], $source === CrmContact::SOURCE_IMPORT ? 'import' : 'manual', $by);
        }

        if ($isNew) {
            self::log($contact, $revive ? 'created' : ($source === CrmContact::SOURCE_IMPORT ? 'imported' : 'created'),
                $revive ? 'Added again (it had been deleted)' : ($source === CrmContact::SOURCE_IMPORT ? 'Imported from a CSV file' : 'Added by hand'), null, null, null, $by);
        } elseif ($changes) {
            $labels = array_map(fn ($k) => self::fieldLabel($k), array_unique($changes));
            self::log($contact, 'field', 'Changed ' . implode(', ', array_slice($labels, 0, 6)) . (count($labels) > 6 ? ' and more' : ''), null, null, null, $by);
        }

        return [$contact->fresh(), []];
    }

    /** A custom field's label by its key, or a standard detail's label. */
    public static function fieldLabel(string $key): string
    {
        static $labels = null;
        if ($labels === null) {
            $labels = Crm::installed() ? CrmField::pluck('label', 'fieldKey')->all() : [];
        }

        return $labels[$key] ?? $key;
    }

    /**
     * The custom fields' values as they are kept: only known fields, each by its type.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    public static function cleanFields(array $in, array $before = []): array
    {
        $out = $before;
        $errors = [];
        foreach (Crm::fields() as $f) {
            if (! array_key_exists($f->fieldKey, $in)) {
                continue;
            }
            $raw = $in[$f->fieldKey];
            $v = is_array($raw) ? '' : trim((string) $raw);
            $err = null;
            switch ($f->type) {
                case 'number':
                    if ($v !== '' && ! is_numeric(str_replace(',', '', $v))) {
                        $err = 'is a number';
                    }
                    $v = $v === '' ? null : (string) (0 + str_replace(',', '', $v));
                    break;
                case 'date':
                    if ($v !== '') {
                        try {
                            $v = Carbon::parse($v)->format('Y-m-d');
                        } catch (\Throwable $e) {
                            $err = 'is a date';
                        }
                    }
                    break;
                case 'select':
                    $options = array_map('strval', (array) ($f->options ?? []));
                    if ($v !== '' && ! in_array($v, $options, true)) {
                        $err = 'is one of: ' . implode(', ', $options);
                    }
                    break;
                case 'checkbox':
                    $v = in_array(strtolower($v), ['1', 'true', 'yes', 'on', 'y'], true) ? '1' : ($v === '' ? null : '0');
                    break;
                case 'url':
                    if ($v !== '' && ! preg_match('#^https?://#i', $v)) {
                        $v = 'https://' . $v;
                    }
                    if ($v !== '' && ! filter_var($v, FILTER_VALIDATE_URL)) {
                        $err = 'is a web address';
                    }
                    break;
                case 'textarea':
                    $v = mb_substr(str_replace("\r", '', is_array($raw) ? '' : (string) $raw), 0, 5000);
                    $v = trim($v);
                    break;
                default:
                    $v = mb_substr($v, 0, 500);
            }
            if ($err) {
                $errors['fields.' . $f->fieldKey] = $f->label . ' ' . $err . '.';
                continue;
            }
            if ($v === null || $v === '') {
                unset($out[$f->fieldKey]);
            } else {
                $out[$f->fieldKey] = $v;
            }
        }

        return [$out, $errors];
    }

    // ==================== companies and tags ====================

    /** Replaces the contact's companies with these (unknown keys are left out). */
    public static function setCompanies(CrmContact $contact, array $keys, string $source, ?int $by): void
    {
        $want = array_values(array_intersect(array_unique(array_map('strval', $keys)), array_keys(Crm::companies())));
        $have = $contact->businessKeys();
        foreach (array_diff($want, $have) as $key) {
            self::addCompany($contact, $key, $source, $by);
        }
        foreach (array_diff($have, $want) as $key) {
            self::removeCompany($contact, $key, $by);
        }
    }

    public static function addCompany(CrmContact $contact, string $key, string $source, ?int $by, ?string $why = null): bool
    {
        if (! Crm::company($key)) {
            return false;
        }
        try {
            $made = CrmContactCompany::firstOrCreate(['contactId' => $contact->id, 'businessKey' => $key], ['source' => $source]);
        } catch (QueryException $e) {
            return false; // added at the same moment by another run
        }
        if ($made->wasRecentlyCreated) {
            self::log($contact, 'company', 'Now a contact of ' . Crm::companyName($key) . ($why ? ' (' . $why . ')' : ''), null, ['businessKey' => $key, 'source' => $source], null, $by);

            return true;
        }

        return false;
    }

    public static function removeCompany(CrmContact $contact, string $key, ?int $by): bool
    {
        $n = CrmContactCompany::where('contactId', $contact->id)->where('businessKey', $key)->delete();
        if ($n) {
            self::log($contact, 'company', 'No longer a contact of ' . Crm::companyName($key), null, ['businessKey' => $key, 'removed' => true], null, $by);
        }

        return $n > 0;
    }

    /** Replaces the contact's tags with these (unknown or deleted tags are left out). */
    public static function setTags(CrmContact $contact, array $ids, string $source, ?int $by): void
    {
        $ids = array_map('intval', $ids);
        $want = CrmTag::active()->whereIn('id', $ids ?: [0])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $have = $contact->tagIds();
        foreach (array_diff($want, $have) as $id) {
            self::addTag($contact, $id, $source, $by);
        }
        foreach (array_diff($have, $want) as $id) {
            self::removeTag($contact, $id, $by);
        }
    }

    public static function addTag(CrmContact $contact, int $tagId, string $source, ?int $by): bool
    {
        $tag = CrmTag::active()->find($tagId);
        if (! $tag) {
            return false;
        }
        try {
            $made = CrmContactTag::firstOrCreate(['contactId' => $contact->id, 'tagId' => $tag->id], ['source' => $source]);
        } catch (QueryException $e) {
            return false;
        }
        if ($made->wasRecentlyCreated) {
            self::log($contact, 'tag', 'Tagged ' . $tag->name, null, ['tagId' => $tag->id, 'source' => $source], null, $by);

            return true;
        }

        return false;
    }

    public static function removeTag(CrmContact $contact, int $tagId, ?int $by): bool
    {
        $n = CrmContactTag::where('contactId', $contact->id)->where('tagId', $tagId)->delete();
        if ($n) {
            $name = (string) CrmTag::where('id', $tagId)->value('name');
            self::log($contact, 'tag', 'Tag ' . ($name ?: '#' . $tagId) . ' taken off', null, ['tagId' => $tagId, 'removed' => true], null, $by);
        }

        return $n > 0;
    }

    // ==================== emailing ====================

    /**
     * Why this contact may not get an email now (from this company of ours, when given), or null.
     * Checks the CRM's own "Do not email", a bounce, Lead Finder's do-not-email list (every
     * account's: an address that asked one of our mailboxes to stop is never emailed from
     * another) and, for a company, an unsubscribe from that company's CRM emails.
     */
    public static function whyNot(CrmContact $contact, ?string $businessKey = null): ?string
    {
        if ($contact->delete_status !== 'active') {
            return 'The contact was deleted.';
        }
        $email = (string) $contact->email;
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'They have no email address.';
        }
        if ($contact->doNotEmail) {
            return 'Marked "Do not email"' . ($contact->doNotEmailWhy ? ': ' . $contact->doNotEmailWhy : '.');
        }
        if ($contact->emailStatus === 'bounced') {
            return 'Their address bounced' . ($contact->bouncedAt ? ' on ' . $contact->bouncedAt->timezone('Asia/Manila')->format('M j, Y') : '') . '.';
        }
        if (($stop = self::suppressed($email)) !== null) {
            return $stop;
        }
        if ($businessKey !== null && ($at = self::unsubscribedFrom($email, $businessKey)) !== null) {
            return 'They unsubscribed from ' . Crm::companyName($businessKey) . '\'s emails on ' . $at->timezone('Asia/Manila')->format('M j, Y') . '.';
        }

        return null;
    }

    /** Lead Finder's do-not-email list, any account: why, or null. */
    public static function suppressed(string $email): ?string
    {
        try {
            if (! Schema::hasTable('outreach_suppressions')) {
                return null;
            }
            $row = OutreachSuppression::query()->active()->blocking()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->first();
        } catch (\Throwable $e) {
            return null;
        }
        if (! $row) {
            return null;
        }
        $labels = OutreachSuppression::getReasonLabels();

        return 'On Lead Finder\'s do-not-email list (' . mb_strtolower($labels[$row->reason] ?? $row->reason) . ').';
    }

    /** When they unsubscribed from a company's CRM emails (its Email flows), or null. */
    public static function unsubscribedFrom(string $email, string $businessKey): ?Carbon
    {
        try {
            $at = MailFlowContact::where('audience', CrmFlows::audienceOf($businessKey))->where('email', mb_strtolower(trim($email)))->value('unsubscribedAt');
        } catch (\Throwable $e) {
            return null;
        }

        return $at ? Carbon::parse($at) : null;
    }

    public static function setDoNotEmail(CrmContact $contact, bool $on, ?string $why, ?int $by): void
    {
        if ((bool) $contact->doNotEmail === $on) {
            return;
        }
        $contact->doNotEmail = $on;
        $contact->doNotEmailWhy = $on ? mb_substr(trim((string) $why) ?: 'Marked by hand', 0, 255) : null;
        $contact->doNotEmailAt = $on ? Carbon::now() : null;
        $contact->lastActivityAt = Carbon::now();
        $contact->save();
        self::log($contact, 'donotemail', $on ? 'Marked "Do not email"' . ($why ? ': ' . $why : '') : 'Can be emailed again', null, null, null, $by);
        if ($on) {
            CrmFlows::stopContact($contact, 'Marked "Do not email" in the CRM');
        }
    }

    public static function delete(CrmContact $contact, ?int $by): void
    {
        if ($contact->delete_status !== 'active') {
            return;
        }
        $contact->delete_status = 'deleted';
        $contact->save();
        self::log($contact, 'deleted', 'Deleted', null, null, null, $by);
        CrmFlows::stopContact($contact, 'The contact was deleted in the CRM');
    }

    // ==================== timeline ====================

    /**
     * Writes a line in the contact's timeline. With a refKey, the same line is written once
     * (false when it was there already).
     */
    public static function log(CrmContact $contact, string $type, string $title, ?string $body = null, ?array $data = null, ?string $refKey = null, ?int $by = null, ?Carbon $at = null): bool
    {
        $at = $at ?? Carbon::now();
        if ($refKey !== null && CrmActivity::where('contactId', $contact->id)->where('refKey', $refKey)->exists()) {
            return false;
        }
        try {
            CrmActivity::create([
                'contactId' => $contact->id, 'type' => mb_substr($type, 0, 24), 'title' => mb_substr($title, 0, 255),
                'body' => $body !== null ? mb_substr($body, 0, 20000) : null, 'data' => $data, 'refKey' => $refKey !== null ? mb_substr($refKey, 0, 80) : null,
                'usersId' => $by, 'happenedAt' => $at, 'delete_status' => 'active',
            ]);
        } catch (QueryException $e) {
            return false;
        }
        if (! $contact->lastActivityAt || $contact->lastActivityAt->lt($at)) {
            CrmContact::where('id', $contact->id)->update(['lastActivityAt' => $at]);
            $contact->lastActivityAt = $at;
        }

        return true;
    }
}
