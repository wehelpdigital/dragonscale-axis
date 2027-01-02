<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Modules\VetDentistry\Services\Keap\KeapClient;

/**
 * The read-only lookups the AI may ask for before it writes (a fixed list: it names them, DS AXIS
 * runs them). Each answer is kept on the draft ("What the AI looked at") and its ids are the only ids
 * the AI may use in a proposed change (SupportAi validates them against known()).
 */
final class SupportLookups
{
    public const TOOLS = [
        'keap_find_contact' => ['args' => ['email'], 'about' => 'the Keap contact(s) with this email'],
        'keap_contact' => ['args' => ['id'], 'about' => 'a Keap contact\'s details, custom fields and tags with dates (leave id out: the customer\'s own contact)'],
        'keap_orders' => ['args' => ['contactId'], 'about' => 'their Keap orders / invoices (leave contactId out: the customer\'s)'],
        'keap_subscriptions' => ['args' => ['contactId'], 'about' => 'their Keap subscriptions (leave contactId out: the customer\'s)'],
        'keap_search_tags' => ['args' => ['name'], 'about' => 'Keap tags whose name has these words (to find a tag\'s id)'],
        'keap_campaigns' => ['args' => [], 'about' => 'the Keap campaigns with their sequences (their ids)'],
        'wp_user_lookup' => ['args' => ['email'], 'about' => 'their account on the course site: last login, each course with access, progress and the Keap tags it needs'],
        'wp_courses' => ['args' => [], 'about' => 'every course on the course site with the Keap tags it needs and the tags it applies'],
    ];

    /**
     * Run one lookup. $ctx: customerEmail, emails (the addresses the thread mentions), and the lookups
     * run so far (to find the customer's contact id).
     *
     * @return array{tool: string, args: array, ok: bool, summary: string, data: mixed, error: ?string}
     */
    public static function run(string $tool, array $args, array $ctx): array
    {
        $item = ['tool' => $tool, 'args' => [], 'ok' => false, 'summary' => '', 'data' => null, 'error' => null];
        try {
            switch ($tool) {
                case 'keap_find_contact':
                    $email = self::email($args['email'] ?? null, $ctx);
                    $item['args'] = ['email' => $email];
                    $found = KeapClient::make()->findByEmail($email);
                    $item['data'] = array_map(fn ($c) => array_intersect_key($c, array_flip(['id', 'name', 'email', 'emails', 'tag_ids', 'created'])), $found);
                    $item['summary'] = $found ? 'Keap: ' . count($found) . ' contact' . (count($found) === 1 ? '' : 's') . ' with ' . $email . ' (' . implode(', ', array_map(fn ($c) => ($c['name'] ?: 'no name') . ' #' . $c['id'], $found)) . ')' : 'Keap: no contact has ' . $email;
                    break;
                case 'keap_contact':
                    $id = self::contactId($args['id'] ?? ($args['contactId'] ?? null), $ctx);
                    $item['args'] = ['id' => $id];
                    $c = KeapClient::make()->contact($id);
                    $c['tags'] = array_slice($c['tags'], 0, 80);
                    $c['custom_fields'] = array_slice($c['custom_fields'], 0, 40);
                    $item['data'] = $c;
                    $item['summary'] = 'Keap contact #' . $id . ' (' . ($c['name'] ?: $c['email']) . '): ' . count($c['tags']) . ' tag' . (count($c['tags']) === 1 ? '' : 's')
                        . ($c['tags'] ? ' (' . implode(', ', array_slice(array_column($c['tags'], 'name'), 0, 6)) . (count($c['tags']) > 6 ? ', …' : '') . ')' : '');
                    break;
                case 'keap_orders':
                    $id = self::contactId($args['contactId'] ?? ($args['id'] ?? null), $ctx);
                    $item['args'] = ['contactId' => $id];
                    $orders = array_slice(KeapClient::make()->orders($id), 0, 15);
                    $item['data'] = $orders;
                    $item['summary'] = 'Keap: ' . count($orders) . ' order' . (count($orders) === 1 ? '' : 's') . ' for #' . $id
                        . ($orders ? ' (newest: ' . ($orders[0]['title'] ?: 'order ' . $orders[0]['id']) . ', ' . $orders[0]['status'] . ', ' . $orders[0]['total'] . ')' : '');
                    break;
                case 'keap_subscriptions':
                    $id = self::contactId($args['contactId'] ?? ($args['id'] ?? null), $ctx);
                    $item['args'] = ['contactId' => $id];
                    $subs = array_slice(KeapClient::make()->subscriptions($id), 0, 15);
                    $item['data'] = $subs;
                    $active = count(array_filter($subs, fn ($s) => $s['active']));
                    $item['summary'] = 'Keap: ' . count($subs) . ' subscription' . (count($subs) === 1 ? '' : 's') . ' for #' . $id . ($subs ? ' (' . $active . ' active)' : '');
                    break;
                case 'keap_search_tags':
                    $name = mb_substr(trim((string) ($args['name'] ?? ($args['q'] ?? ''))), 0, 60);
                    if ($name === '') {
                        throw new \InvalidArgumentException('No words to look for.');
                    }
                    $item['args'] = ['name' => $name];
                    $tags = KeapClient::make()->searchTags($name, 30);
                    $item['data'] = $tags;
                    $item['summary'] = 'Keap tags with "' . $name . '": ' . ($tags ? implode(', ', array_map(fn ($t) => $t['name'] . ' (' . $t['id'] . ')', array_slice($tags, 0, 8))) . (count($tags) > 8 ? ', …' : '') : 'none');
                    break;
                case 'keap_campaigns':
                    $list = array_slice(KeapClient::make()->campaigns(true), 0, 30);
                    $item['data'] = array_map(fn ($c) => ['id' => $c['id'], 'name' => $c['name'], 'published' => $c['published'],
                        'sequences' => array_map(fn ($s) => ['id' => $s['id'], 'name' => $s['name']], array_slice($c['sequences'] ?? [], 0, 20))], $list);
                    $item['summary'] = 'Keap: ' . count($list) . ' campaign' . (count($list) === 1 ? '' : 's');
                    break;
                case 'wp_user_lookup':
                    $email = self::email($args['email'] ?? null, $ctx);
                    $item['args'] = ['email' => $email];
                    $data = SupportCourse::lookup($email);
                    $item['data'] = $data;
                    if (empty($data['found'])) {
                        $item['summary'] = 'Course site: no account with ' . $email;
                    } else {
                        $open = array_filter($data['courses'] ?? [], fn ($c) => $c['access']);
                        $item['summary'] = 'Course site: account ' . ($data['user']['login'] ?? $email) . ', last login ' . (($data['user']['last_login'] ?? null) ?: 'never')
                            . ', can open ' . count($open) . ' of ' . count($data['courses'] ?? []) . ' course' . (count($data['courses'] ?? []) === 1 ? '' : 's');
                    }
                    break;
                case 'wp_courses':
                    $courses = array_slice(SupportCourse::courses(), 0, 80);
                    $item['data'] = $courses;
                    $item['summary'] = 'Course site: ' . count($courses) . ' course' . (count($courses) === 1 ? '' : 's');
                    break;
                default:
                    throw new \InvalidArgumentException('Not a lookup DS AXIS knows.');
            }
            $item['ok'] = true;
        } catch (\Throwable $e) {
            $item['error'] = mb_substr($e->getMessage(), 0, 300);
            $item['summary'] = self::TOOLS[$tool]['about'] ?? $tool;
        }

        return $item;
    }

    /** An email the AI may look up: the customer's, or one written in the thread. */
    private static function email($email, array $ctx): string
    {
        $email = strtolower(trim((string) ($email ?: $ctx['customerEmail'])));
        $allowed = array_map('strtolower', array_merge([(string) $ctx['customerEmail']], (array) ($ctx['emails'] ?? [])));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! in_array($email, $allowed, true)) {
            throw new \InvalidArgumentException('Only the customer\'s email, or one written in the emails, can be looked up.');
        }

        return $email;
    }

    /** A Keap contact id the lookups found (the customer's when none is named). */
    private static function contactId($id, array $ctx): string
    {
        $known = self::known((array) ($ctx['done'] ?? []))['contacts'];
        $id = trim((string) $id);
        if ($id === '' || ! preg_match('/^\d+$/', $id)) {
            $id = (string) ($ctx['contactId'] ?? '') ?: (string) (array_key_first($known) ?? '');
        }
        if ($id === '') {
            throw new \InvalidArgumentException('No Keap contact was found first (keap_find_contact).');
        }
        if (! isset($known[$id]) && $id !== (string) ($ctx['contactId'] ?? '')) {
            throw new \InvalidArgumentException('Contact ' . $id . ' was not found by a lookup.');
        }

        return $id;
    }

    /**
     * What the lookups found, by id: the only ids a proposed change may use.
     *
     * @return array{contacts: array<string, array>, tags: array<string, string>, contactTags: array<string, array<string, string>>,
     *               sequences: array<string, array>, courses: array<string, string>, wpUsers: array<string, array>}
     */
    public static function known(array $done): array
    {
        $k = ['contacts' => [], 'tags' => [], 'contactTags' => [], 'sequences' => [], 'courses' => [], 'wpUsers' => []];
        foreach ($done as $item) {
            if (empty($item['ok'])) {
                continue;
            }
            $data = $item['data'];
            switch ($item['tool']) {
                case 'keap_find_contact':
                    foreach ((array) $data as $c) {
                        $k['contacts'][(string) $c['id']] = ['name' => $c['name'] ?? '', 'email' => $c['email'] ?? ''];
                    }
                    break;
                case 'keap_contact':
                    $id = (string) ($data['id'] ?? '');
                    $k['contacts'][$id] = ['name' => $data['name'] ?? '', 'email' => $data['email'] ?? ''];
                    foreach ((array) ($data['tags'] ?? []) as $t) {
                        $k['tags'][(string) $t['id']] = (string) $t['name'];
                        $k['contactTags'][$id][(string) $t['id']] = (string) $t['name'];
                    }
                    break;
                case 'keap_search_tags':
                    foreach ((array) $data as $t) {
                        $k['tags'][(string) $t['id']] = (string) $t['name'];
                    }
                    break;
                case 'keap_campaigns':
                    foreach ((array) $data as $c) {
                        foreach ((array) ($c['sequences'] ?? []) as $s) {
                            $k['sequences'][$c['id'] . '/' . $s['id']] = ['campaignId' => (string) $c['id'], 'campaignName' => (string) $c['name'], 'sequenceId' => (string) $s['id'], 'sequenceName' => (string) $s['name']];
                        }
                    }
                    break;
                case 'wp_user_lookup':
                    if (! empty($data['found'])) {
                        $k['wpUsers'][strtolower((string) ($item['args']['email'] ?? ''))] = $data['user'] ?? [];
                        foreach ((array) ($data['keap']['tags'] ?? []) as $t) {
                            if (isset($t['id'])) {
                                $k['tags'][(string) $t['id']] ??= (string) ($t['name'] ?? '');
                            }
                        }
                        if (! empty($data['keap']['contact_id'])) {
                            $k['contacts'][(string) $data['keap']['contact_id']] ??= ['name' => $data['user']['name'] ?? '', 'email' => $item['args']['email'] ?? ''];
                        }
                    }
                    foreach ((array) ($data['courses'] ?? []) as $c) {
                        $k['courses'][(string) $c['id']] = (string) $c['title'];
                        foreach ((array) ($c['tags_needed'] ?? []) as $tid) {
                            $k['tags'][(string) $tid] ??= '';
                        }
                    }
                    break;
                case 'wp_courses':
                    foreach ((array) $data as $c) {
                        $k['courses'][(string) $c['id']] = (string) $c['title'];
                        foreach (array_merge((array) ($c['tags_needed'] ?? []), (array) ($c['tags_applied_on_enrol'] ?? [])) as $tid) {
                            $k['tags'][(string) $tid] ??= '';
                        }
                    }
                    break;
            }
        }

        return $k;
    }

    /** The lookups' answers, short, for the AI's second step. */
    public static function forAi(array $done): string
    {
        $out = [];
        foreach ($done as $item) {
            $out[] = ['lookup' => $item['tool'], 'args' => $item['args'], 'ok' => $item['ok'],
                'result' => $item['ok'] ? $item['data'] : null, 'error' => $item['error']];
        }
        $json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return mb_strlen($json) > 40000 ? mb_substr($json, 0, 40000) . "\n… (cut)" : $json;
    }
}
