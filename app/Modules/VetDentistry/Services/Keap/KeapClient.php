<?php

namespace App\Modules\VetDentistry\Services\Keap;

use App\Modules\VetDentistry\Models\VdSupportSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Keap's REST API with a Service Account Key (Keap > Settings > API), sent as X-Keap-API-Key.
 * No browser, no extension: it works with Chrome closed and does not break when Keap changes its screens.
 *
 * REST v2 only (checked against Keap's v2 OpenAPI description, 2027-01-02: v1 is marked deprecated and
 * every call below has a v2 form):
 *
 *   GET  /v2/contacts?filter=email==…&fields=…&page_size=…       contacts[], next_page_token
 *   GET  /v2/contacts/{id}?fields=…                             the contact (ids are strings)
 *   GET  /v2/contacts/{id}/tags                                 tags[{tag{id,name,category}, applied_time}]
 *   GET  /v2/contacts/model                                     custom_fields[{id,label,field_name,field_type}]
 *   GET  /v2/tags?page_size=…                                   tags[{id,name,description,category}]
 *   GET  /v2/tags/{id}
 *   POST /v2/tags/{tag_id}/contacts:applyTags   {contact_ids}   results{contactId: …}
 *   POST /v2/tags/{tag_id}/contacts:removeTags  {contact_ids}   204
 *   GET  /v2/campaigns?page_size=…                              campaigns[{id,name,published_status,…}]
 *   GET  /v2/campaigns/{id}/sequences                           sequences[{id,name,active_contact_count}]
 *   POST /v2/campaigns/{cid}/sequences/{sid}:addContacts {contact_ids}  add_to_sequence_results{id: SUCCESS|ALREADY_IN_SEQUENCE|…}
 *   GET  /v2/orders?filter=contact_id==…                        orders[{id,title,status,total{formatted_amount},order_items[]…}]
 *   GET  /v2/subscriptions?filter=contact_id==…                 subscriptions[{id,active,product_id,billing_amount,…}]
 *   GET  /v2/contacts/{id}/notes                                notes[{id,title,text,type,create_time}]
 *   POST /v2/contacts/{id}/notes {title, text}
 *
 * Errors are KeapError (401 wrong key, 403, 404, 429 with a cool-down, timeouts). Keap allows a key
 * about 10 calls a second and 240 a minute: a 429 stops every call for the time Keap asks (Retry-After,
 * else 30 s) and says so. Read lookups (tags, campaigns, the custom fields' names) are cached a few
 * minutes, a contact a minute; a change forgets that contact. The key is never logged or shown.
 */
final class KeapClient
{
    public const BASE = 'https://api.infusionsoft.com/crm/rest';

    private const TIMEOUT = 20;

    private const CONTACT_FIELDS = 'given_name,family_name,middle_name,preferred_name,email_addresses,phone_numbers,addresses,company,job_title,website,birth_date,time_zone,owner_id,leadsource_id,custom_fields,tag_ids,create_time,update_time';

    private const LIST_FIELDS = 'given_name,family_name,email_addresses,phone_numbers,tag_ids,create_time,update_time';

    public function __construct(private string $key)
    {
    }

    /** The saved key's client; KeapError no_key when there is none. */
    public static function make(): self
    {
        $key = trim((string) VdSupportSetting::get('keap.key', ''));
        if ($key === '') {
            throw new KeapError('no_key', 'Add Keap\'s Service Account Key in Email support > Settings first.');
        }

        return new self($key);
    }

    /** A client for a key that is not saved yet (Settings' "Test" before Save). */
    public static function withKey(string $key): self
    {
        return new self(trim($key));
    }

    public static function configured(): bool
    {
        return trim((string) VdSupportSetting::get('keap.key', '')) !== '';
    }

    /** The Keap app's address for a contact (Settings' "Keap app name", e.g. ab123), or null. */
    public static function contactUrl(?string $contactId): ?string
    {
        $app = strtolower(trim((string) VdSupportSetting::get('keap.app', '')));
        if ($contactId === null || $contactId === '' || ! preg_match('/^[a-z0-9]{2,20}$/', $app)) {
            return null;
        }

        return 'https://' . $app . '.infusionsoft.com/Contact/manageContact.jsp?view=edit&ID=' . rawurlencode($contactId);
    }

    // ---------------------------------------------------------------- reading

    /** Whether the key works: one small call. @return array{ok: true, tags: int} */
    public function test(): array
    {
        $json = $this->request('GET', '/v2/tags', ['page_size' => 1], null, false);

        return ['ok' => true, 'tags' => count((array) ($json['tags'] ?? []))];
    }

    /** @return array<int, array> the contacts with this email (short form) */
    public function findByEmail(string $email): array
    {
        $email = strtolower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [];
        }

        return $this->cached('find.' . md5($email), 60, function () use ($email) {
            $json = $this->request('GET', '/v2/contacts', ['filter' => 'email==' . self::safe($email), 'fields' => self::LIST_FIELDS, 'page_size' => 20]);

            return array_map([self::class, 'shortContact'], array_values((array) ($json['contacts'] ?? [])));
        });
    }

    /** Contacts by email, by a name ("Ann", "Ann Lee", prefixes), or by their id. @return array<int, array> */
    public function search(string $q): array
    {
        $q = trim(preg_replace('/\s+/', ' ', $q));
        if ($q === '') {
            return [];
        }
        if (str_contains($q, '@')) {
            if (filter_var($q, FILTER_VALIDATE_EMAIL)) {
                return $this->findByEmail($q);
            }
            $json = $this->request('GET', '/v2/contacts', ['filter' => 'email==' . self::safe($q) . '*', 'fields' => self::LIST_FIELDS, 'page_size' => 25]);

            return array_map([self::class, 'shortContact'], array_values((array) ($json['contacts'] ?? [])));
        }
        if (ctype_digit($q)) {
            try {
                return [self::shortContact($this->rawContact($q))];
            } catch (KeapError $e) {
                if ($e->reason === 'not_found') {
                    return [];
                }
                throw $e;
            }
        }
        $words = explode(' ', self::safe($q));
        $filters = count($words) >= 2
            ? ['given_name==' . $words[0] . '*;family_name==' . $words[count($words) - 1] . '*']
            : ['given_name==' . $words[0] . '*', 'family_name==' . $words[0] . '*'];
        $out = [];
        foreach ($filters as $filter) {
            $json = $this->request('GET', '/v2/contacts', ['filter' => $filter, 'fields' => self::LIST_FIELDS, 'page_size' => 25]);
            foreach ((array) ($json['contacts'] ?? []) as $c) {
                $short = self::shortContact((array) $c);
                $out[$short['id']] = $short;
            }
        }

        return array_values($out);
    }

    /** A contact with its custom fields (named) and its tags (with when they were applied). */
    public function contact(string $id): array
    {
        $id = self::id($id);
        $raw = $this->rawContact($id);
        $labels = $this->customFieldLabels();
        $c = self::shortContact($raw);
        $c['middle_name'] = (string) ($raw['middle_name'] ?? '');
        $c['addresses'] = array_values(array_map(fn ($a) => [
            'field' => (string) ($a['field'] ?? ''),
            'line1' => (string) ($a['line1'] ?? ''), 'line2' => (string) ($a['line2'] ?? ''),
            'locality' => (string) ($a['locality'] ?? ''), 'region' => (string) ($a['region'] ?? ($a['region_code'] ?? '')),
            'postal_code' => (string) ($a['postal_code'] ?? ($a['zip_code'] ?? '')), 'country_code' => (string) ($a['country_code'] ?? ''),
        ], (array) ($raw['addresses'] ?? [])));
        $company = $raw['company'] ?? null;
        $c['company'] = is_array($company) ? (string) ($company['company_name'] ?? ($company['name'] ?? '')) : (string) ($company ?? '');
        foreach (['job_title', 'website', 'birth_date', 'time_zone', 'owner_id', 'leadsource_id', 'preferred_name'] as $k) {
            $c[$k] = is_scalar($raw[$k] ?? null) ? (string) $raw[$k] : '';
        }
        $c['custom_fields'] = [];
        foreach ((array) ($raw['custom_fields'] ?? []) as $f) {
            $value = $f['content'] ?? null;
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $fid = (string) ($f['id'] ?? '');
            $c['custom_fields'][] = ['id' => $fid, 'label' => $labels[$fid] ?? ('Field ' . $fid),
                'value' => is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE)];
        }
        $c['tags'] = $this->contactTags($id);

        return $c;
    }

    /** @return array<int, array{id: string, name: string, category: string, applied: string}> newest first */
    public function contactTags(string $id): array
    {
        $id = self::id($id);

        return $this->cached('ctags.' . $id, 60, function () use ($id) {
            $items = $this->pages('/v2/contacts/' . rawurlencode($id) . '/tags', ['page_size' => 1000], 'tags', 3);
            $out = [];
            foreach ($items as $row) {
                $tag = (array) ($row['tag'] ?? $row);
                $out[] = ['id' => (string) ($tag['id'] ?? ''), 'name' => (string) ($tag['name'] ?? ''),
                    'category' => (string) (($tag['category']['name'] ?? null) ?: ($tag['category']['id'] ?? '')), 'applied' => (string) ($row['applied_time'] ?? ($row['date_applied'] ?? ''))];
            }
            usort($out, fn ($a, $b) => strcmp($b['applied'], $a['applied']));

            return $out;
        });
    }

    /** Every tag of the account (cached 10 minutes). @return array<int, array{id: string, name: string, category: string, description: string}> */
    public function tags(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget($this->cacheKey('tags'));
        }

        return $this->cached('tags', 600, function () {
            $out = [];
            foreach ($this->pages('/v2/tags', ['page_size' => 1000], 'tags', 10) as $t) {
                $out[] = ['id' => (string) ($t['id'] ?? ''), 'name' => (string) ($t['name'] ?? ''), 'description' => (string) ($t['description'] ?? ''),
                    'category' => (string) (($t['category']['name'] ?? null) ?: ($t['category']['id'] ?? ''))];
            }
            usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

            return $out;
        });
    }

    /** Tags whose name (or id) has these words. @return array<int, array> */
    public function searchTags(string $q, int $max = 50): array
    {
        $words = array_filter(explode(' ', mb_strtolower(trim(preg_replace('/\s+/', ' ', $q)))));
        $out = [];
        foreach ($this->tags() as $t) {
            $hay = mb_strtolower($t['name'] . ' ' . $t['category'] . ' ' . $t['id']);
            $all = true;
            foreach ($words as $w) {
                if (! str_contains($hay, $w)) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                $out[] = $t;
                if (count($out) >= $max) {
                    break;
                }
            }
        }

        return $out;
    }

    public function tag(string $id): ?array
    {
        $id = self::id($id);
        foreach ($this->tags() as $t) {
            if ($t['id'] === $id) {
                return $t;
            }
        }

        return null;
    }

    /** The campaigns (cached 10 minutes), each with its sequences when asked. @return array<int, array> */
    public function campaigns(bool $withSequences = true, bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget($this->cacheKey('campaigns'));
        }
        $list = $this->cached('campaigns', 600, function () {
            $out = [];
            foreach ($this->pages('/v2/campaigns', ['page_size' => 200], 'campaigns', 5) as $c) {
                $out[] = ['id' => (string) ($c['id'] ?? ''), 'name' => (string) ($c['name'] ?? ''),
                    'published' => (bool) ($c['published_status'] ?? false), 'active' => (int) ($c['active_contact_count'] ?? 0)];
            }
            usort($out, fn ($a, $b) => ($b['published'] <=> $a['published']) ?: strcasecmp($a['name'], $b['name']));

            return $out;
        });
        if ($withSequences) {
            foreach ($list as $i => $c) {
                $list[$i]['sequences'] = $i < 40 ? $this->sequences($c['id'], $fresh) : [];
            }
        }

        return $list;
    }

    /** @return array<int, array{id: string, name: string, active: int}> */
    public function sequences(string $campaignId, bool $fresh = false): array
    {
        $campaignId = self::id($campaignId);
        if ($fresh) {
            Cache::forget($this->cacheKey('seq.' . $campaignId));
        }

        return $this->cached('seq.' . $campaignId, 600, function () use ($campaignId) {
            $out = [];
            foreach ($this->pages('/v2/campaigns/' . rawurlencode($campaignId) . '/sequences', ['page_size' => 200], 'sequences', 3) as $s) {
                $out[] = ['id' => (string) ($s['id'] ?? ''), 'name' => (string) ($s['name'] ?? ''), 'active' => (int) ($s['active_contact_count'] ?? 0)];
            }

            return $out;
        });
    }

    /** @return array<int, array> newest first */
    public function orders(string $contactId): array
    {
        $contactId = self::id($contactId);

        return $this->cached('orders.' . $contactId, 60, function () use ($contactId) {
            $out = [];
            foreach ($this->pages('/v2/orders', ['filter' => 'contact_id==' . $contactId, 'page_size' => 100], 'orders', 2) as $o) {
                $out[] = [
                    'id' => (string) ($o['id'] ?? ''), 'title' => (string) ($o['title'] ?? ''), 'status' => (string) ($o['status'] ?? ''),
                    'total' => self::money($o['total'] ?? null), 'paid' => self::money($o['total_paid'] ?? null), 'due' => self::money($o['total_due'] ?? null),
                    'date' => (string) (($o['order_time'] ?? null) ?: ($o['creation_time'] ?? '')), 'invoice' => (string) ($o['invoice_number'] ?? ''),
                    'refund' => (string) ($o['refund_status'] ?? ''),
                    'items' => array_values(array_map(fn ($it) => ['name' => (string) (($it['name'] ?? null) ?: ($it['product']['name'] ?? '')),
                        'quantity' => (int) ($it['quantity'] ?? 1), 'price' => self::money($it['price_per_unit'] ?? null),
                        'productId' => (string) ($it['product']['id'] ?? '')], (array) ($o['order_items'] ?? []))),
                ];
            }
            usort($out, fn ($a, $b) => strcmp($b['date'], $a['date']));

            return $out;
        });
    }

    /** @return array<int, array> */
    public function subscriptions(string $contactId): array
    {
        $contactId = self::id($contactId);

        return $this->cached('subs.' . $contactId, 60, function () use ($contactId) {
            $out = [];
            foreach ($this->pages('/v2/subscriptions', ['filter' => 'contact_id==' . $contactId, 'page_size' => 100], 'subscriptions', 2) as $s) {
                $out[] = [
                    'id' => (string) ($s['id'] ?? ''), 'active' => (bool) ($s['active'] ?? false), 'productId' => (string) ($s['product_id'] ?? ''),
                    'planId' => (string) ($s['subscription_plan_id'] ?? ''), 'amount' => self::money($s['billing_amount'] ?? null),
                    'cycle' => trim((string) ($s['billing_frequency'] ?? '') . ' ' . (string) ($s['billing_cycle'] ?? '')),
                    'start' => (string) ($s['start_date'] ?? ''), 'nextBill' => (string) ($s['next_bill_date'] ?? ''),
                    'end' => (string) ($s['end_date'] ?? ''), 'stopped' => (string) ($s['reason_stopped'] ?? ''),
                ];
            }

            return $out;
        });
    }

    /** @return array<int, array> newest first */
    public function notes(string $contactId): array
    {
        $contactId = self::id($contactId);

        return $this->cached('notes.' . $contactId, 60, function () use ($contactId) {
            $out = [];
            foreach ($this->pages('/v2/contacts/' . rawurlencode($contactId) . '/notes', ['page_size' => 50], 'notes', 1) as $n) {
                $out[] = ['id' => (string) ($n['id'] ?? ''), 'title' => (string) ($n['title'] ?? ''), 'text' => (string) ($n['text'] ?? ($n['body'] ?? '')),
                    'type' => (string) ($n['type'] ?? ''), 'created' => (string) (($n['create_time'] ?? null) ?: ($n['date_created'] ?? ''))];
            }
            usort($out, fn ($a, $b) => strcmp($b['created'], $a['created']));

            return $out;
        });
    }

    /** The contact custom fields' names (cached an hour). @return array<string, string> id => label */
    public function customFieldLabels(): array
    {
        try {
            return $this->cached('model', 3600, function () {
                $json = $this->request('GET', '/v2/contacts/model');
                $out = [];
                foreach ((array) ($json['custom_fields'] ?? []) as $f) {
                    $out[(string) ($f['id'] ?? '')] = (string) (($f['label'] ?? null) ?: ($f['field_name'] ?? ''));
                }

                return $out;
            });
        } catch (KeapError $e) {
            if (in_array($e->reason, ['bad_key', 'rate_limited', 'no_answer'], true)) {
                throw $e;
            }

            return []; // the names only: the fields still show with their ids
        }
    }

    // ---------------------------------------------------------------- changing (only after a person's approval)

    public function applyTag(string $contactId, string $tagId): array
    {
        [$contactId, $tagId] = [self::id($contactId), self::id($tagId)];
        $json = $this->request('POST', '/v2/tags/' . rawurlencode($tagId) . '/contacts:applyTags', null, ['contact_ids' => [$contactId]]);
        $said = (string) (($json['results'] ?? [])[$contactId] ?? '');
        if ($said !== '' && preg_match('/fail|error|not_?found|does_?not_?exist|invalid|denied/i', $said)) {
            throw new KeapError('failed', 'Keap did not apply the tag: ' . $said . '.');
        }
        $this->forgetContact($contactId);

        return ['result' => $said ?: 'SUCCESS'];
    }

    public function removeTag(string $contactId, string $tagId): array
    {
        [$contactId, $tagId] = [self::id($contactId), self::id($tagId)];
        $json = $this->request('POST', '/v2/tags/' . rawurlencode($tagId) . '/contacts:removeTags', null, ['contact_ids' => [$contactId]]);
        $this->forgetContact($contactId);

        return ['result' => 'REMOVED'] + (is_array($json) ? $json : []);
    }

    /** @return array{result: string} SUCCESS or ALREADY_IN_SEQUENCE */
    public function addToSequence(string $campaignId, string $sequenceId, string $contactId): array
    {
        [$campaignId, $sequenceId, $contactId] = [self::id($campaignId), self::id($sequenceId), self::id($contactId)];
        $json = $this->request('POST', '/v2/campaigns/' . rawurlencode($campaignId) . '/sequences/' . rawurlencode($sequenceId) . ':addContacts', null, ['contact_ids' => [$contactId]]);
        $said = strtoupper((string) (($json['add_to_sequence_results'] ?? [])[$contactId] ?? 'SUCCESS'));
        if (! in_array($said, ['SUCCESS', 'ALREADY_IN_SEQUENCE'], true)) {
            throw new KeapError('failed', $said === 'CONTACT_DOES_NOT_EXIST' ? 'Keap says this contact does not exist.' : 'Keap did not add the contact to the sequence (' . $said . ').');
        }

        return ['result' => $said];
    }

    public function addNote(string $contactId, string $title, string $text): array
    {
        $contactId = self::id($contactId);
        $json = $this->request('POST', '/v2/contacts/' . rawurlencode($contactId) . '/notes', null,
            ['title' => mb_substr(trim($title) ?: 'Note from DS AXIS', 0, 250), 'text' => mb_substr($text, 0, 5000)]);
        Cache::forget($this->cacheKey('notes.' . $contactId));

        return ['id' => (string) ($json['id'] ?? '')];
    }

    public function forgetContact(string $contactId): void
    {
        foreach (['contact.', 'ctags.', 'orders.', 'subs.', 'notes.'] as $k) {
            Cache::forget($this->cacheKey($k . $contactId));
        }
    }

    // ---------------------------------------------------------------- the wire

    private function rawContact(string $id): array
    {
        $id = self::id($id);

        return $this->cached('contact.' . $id, 60, fn () => $this->request('GET', '/v2/contacts/' . rawurlencode($id), ['fields' => self::CONTACT_FIELDS]));
    }

    /** Every page of a list (at most $max pages). */
    private function pages(string $path, array $query, string $key, int $max): array
    {
        $items = [];
        $token = null;
        for ($i = 0; $i < $max; $i++) {
            $json = $this->request('GET', $path, $query + ($token ? ['page_token' => $token] : []));
            foreach ((array) ($json[$key] ?? []) as $row) {
                $items[] = (array) $row;
            }
            $token = (string) ($json['next_page_token'] ?? '');
            if ($token === '' || empty($json[$key])) {
                break;
            }
        }

        return $items;
    }

    /** @throws KeapError */
    private function request(string $method, string $path, ?array $query = null, ?array $body = null, bool $coolDown = true): array
    {
        if ($this->key === '') {
            throw new KeapError('no_key', 'Add Keap\'s Service Account Key in Email support > Settings first.');
        }
        $until = (int) Cache::get($this->cacheKey('cooldown'), 0);
        if ($coolDown && $until > time()) {
            $wait = $until - time();
            throw new KeapError('rate_limited', 'Keap asked us to slow down: try again in ' . $wait . ' second' . ($wait === 1 ? '' : 's') . '.', 429, $wait);
        }
        $url = self::BASE . $path;
        try {
            $http = Http::withHeaders(['X-Keap-API-Key' => $this->key, 'Accept' => 'application/json'])
                ->timeout(self::TIMEOUT)->connectTimeout(8);
            $res = $method === 'GET' ? $http->get($url, $query ?? []) : $http->post($url, $body ?? []);
        } catch (ConnectionException $e) {
            throw new KeapError('no_answer', 'Keap did not answer in time. Try again in a minute.');
        }

        return $this->read($res);
    }

    private function read(Response $res): array
    {
        $status = $res->status();
        if ($res->successful()) {
            $json = $res->json();

            return is_array($json) ? $json : [];
        }
        $said = trim((string) ($res->json('message') ?: $res->json('error.message') ?: ''));
        $said = $said !== '' ? ' Keap said: "' . mb_substr($said, 0, 200) . '"' : '';
        if ($status === 429) {
            $wait = (int) $res->header('Retry-After');
            $wait = $wait > 0 ? min($wait, 900) : 30;
            Cache::put($this->cacheKey('cooldown'), time() + $wait, $wait + 5);
            throw new KeapError('rate_limited', 'Keap says there were too many calls (it allows about 240 a minute). Wait ' . $wait . ' seconds and try again.', 429, $wait);
        }
        [$reason, $words] = match (true) {
            $status === 401 => ['bad_key', 'Keap did not accept the key (401). Make a new Service Account Key in Keap (Settings > API) and paste it in Email support > Settings.'],
            $status === 403 => ['forbidden', 'Keap refused this (403): the key is not allowed to do it.'],
            $status === 404 => ['not_found', 'Keap has no such record (404).'],
            $status === 400 || $status === 422 => ['bad_request', 'Keap could not read the request (' . $status . ').'],
            $status >= 500 => ['keap_down', 'Keap had a problem on its side (' . $status . '). Try again in a few minutes.'],
            default => ['http_' . $status, 'Keap answered ' . $status . '.'],
        };

        throw new KeapError($reason, $words . $said, $status);
    }

    private function cached(string $what, int $seconds, \Closure $get)
    {
        $key = $this->cacheKey($what);
        $hit = Cache::get($key);
        if ($hit !== null) {
            return $hit;
        }
        $value = $get();
        Cache::put($key, $value, $seconds);

        return $value;
    }

    /** Cache keys are per key (a new key, another Keap account: nothing mixed). */
    private function cacheKey(string $what): string
    {
        return 'vd.keap.' . substr(hash('sha256', $this->key), 0, 12) . '.' . $what;
    }

    // ---------------------------------------------------------------- shapes

    public static function shortContact(array $c): array
    {
        $emails = array_values(array_filter(array_map(fn ($e) => ['email' => strtolower((string) ($e['email'] ?? '')), 'field' => (string) ($e['field'] ?? '')],
            (array) ($c['email_addresses'] ?? [])), fn ($e) => $e['email'] !== ''));
        $phones = array_values(array_filter(array_map(fn ($p) => ['number' => (string) ($p['number'] ?? ''), 'field' => (string) ($p['field'] ?? ''), 'type' => (string) ($p['type'] ?? '')],
            (array) ($c['phone_numbers'] ?? [])), fn ($p) => $p['number'] !== ''));
        $given = trim((string) ($c['given_name'] ?? ''));
        $family = trim((string) ($c['family_name'] ?? ''));

        return [
            'id' => (string) ($c['id'] ?? ''),
            'given_name' => $given, 'family_name' => $family, 'name' => trim($given . ' ' . $family),
            'email' => $emails[0]['email'] ?? '', 'emails' => $emails, 'phones' => $phones,
            'tag_ids' => array_values(array_map('strval', (array) ($c['tag_ids'] ?? []))),
            'created' => (string) ($c['create_time'] ?? ''), 'updated' => (string) ($c['update_time'] ?? ''),
        ];
    }

    private static function money($v): string
    {
        if (is_array($v)) {
            if (! empty($v['formatted_amount'])) {
                return (string) $v['formatted_amount'];
            }
            if (isset($v['amount'])) {
                return trim(number_format((float) $v['amount'], 2) . ' ' . (string) ($v['currency_code'] ?? ''));
            }

            return '';
        }

        return is_numeric($v) ? number_format((float) $v, 2) : (string) ($v ?? '');
    }

    /** Keap ids are digits: anything else is refused before it reaches a URL. */
    private static function id(string $id): string
    {
        $id = trim($id);
        if (! preg_match('/^\d{1,20}$/', $id)) {
            throw new KeapError('bad_request', 'That is not a Keap id: ' . mb_substr($id, 0, 30) . '.');
        }

        return $id;
    }

    /** A value for a filter: no ";" (it joins filters), "*" or "=" (they are operators). */
    private static function safe(string $v): string
    {
        return trim(str_replace([';', '*', '=', ','], ' ', $v));
    }
}
