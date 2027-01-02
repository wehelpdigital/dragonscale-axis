<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Models\User;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use App\Modules\VetDentistry\Services\Keap\KeapClient;
use Carbon\Carbon;

/**
 * Merge fields in templates and replies: {customer.first_name} and the others of fields().
 *
 * Keap's and the course site's fields are looked up only when the words use them. {password_link}
 * stays as it is until the reply is sent (after a person approved it): SupportSend asks the course
 * site for the link then. A field that is not one of these is left as written and reported as
 * unknown, which the page shows as a warning before sending.
 */
final class SupportMerge
{
    public const PASSWORD = '{password_link}';

    /** @return array<string, string> field => what it gives */
    public static function fields(): array
    {
        return [
            'customer.first_name' => 'The customer\'s first name',
            'customer.last_name' => 'The customer\'s last name',
            'customer.name' => 'The customer\'s full name',
            'customer.email' => 'The customer\'s email address',
            'ticket.number' => 'The ticket number (VD-000123)',
            'ticket.subject' => 'The ticket\'s subject',
            'agent.name' => 'Your name',
            'agent.first_name' => 'Your first name',
            'company.name' => 'Our company\'s name',
            'keap.contact_id' => 'Their Keap contact id',
            'keap.tags' => 'Their Keap tags',
            'course.list' => 'The courses they can open',
            'course.missing' => 'The courses they cannot open',
            'password_link' => 'A link to set a new password (made when the email is sent)',
            'today' => 'Today\'s date',
        ];
    }

    /** The merge fields in the words that are not known ones (no lookups). @return string[] */
    public static function unknown(string $text): array
    {
        preg_match_all('/\{\s*([a-z_]+(?:\.[a-z_]+)?)\s*\}/i', $text, $m);
        $fields = self::fields();

        return array_values(array_unique(array_map(fn ($f) => '{' . $f . '}', array_filter($m[1] ?? [], fn ($f) => ! array_key_exists(strtolower($f), $fields)))));
    }

    /**
     * @return array{text: string, unknown: string[], empty: string[], notes: string[]}
     */
    public static function render(string $text, VdSupportTicket $t, ?User $agent = null): array
    {
        $unknown = [];
        $empty = [];
        $notes = [];
        $fields = self::fields();
        $cache = [];
        $out = preg_replace_callback('/\{\s*([a-z_]+(?:\.[a-z_]+)?)\s*\}/i', function ($m) use ($t, $agent, $fields, &$unknown, &$empty, &$notes, &$cache) {
            $key = strtolower($m[1]);
            if (! array_key_exists($key, $fields)) {
                $unknown[] = '{' . $m[1] . '}';

                return $m[0];
            }
            if ($key === 'password_link') {
                return self::PASSWORD;
            }
            if (! array_key_exists($key, $cache)) {
                [$value, $note] = self::value($key, $t, $agent);
                $cache[$key] = $value;
                if ($note) {
                    $notes[] = $note;
                }
            }
            if ($cache[$key] === '') {
                $empty[] = '{' . $key . '}';
            }

            return $cache[$key];
        }, $text);

        return ['text' => (string) $out, 'unknown' => array_values(array_unique($unknown)), 'empty' => array_values(array_unique($empty)), 'notes' => array_values(array_unique($notes))];
    }

    /** @return array{0: string, 1: ?string} the value, and why it is empty when it had to be */
    private static function value(string $key, VdSupportTicket $t, ?User $agent): array
    {
        $name = trim((string) $t->customerName);
        $parts = $name !== '' ? preg_split('/\s+/', $name) : [];

        switch ($key) {
            case 'customer.first_name':
                return [$t->firstName(), null];
            case 'customer.last_name':
                return [count($parts) > 1 ? (string) end($parts) : '', null];
            case 'customer.name':
                return [$name !== '' ? $name : $t->firstName(), null];
            case 'customer.email':
                return [(string) $t->customerEmail, null];
            case 'ticket.number':
                return [(string) $t->number, null];
            case 'ticket.subject':
                return [trim((string) preg_replace('/\s*\[\s*[A-Z]{1,10}-\d{1,12}\s*\]\s*/i', ' ', (string) $t->subject)), null];
            case 'agent.name':
                return [trim((string) ($agent?->name ?? '')), null];
            case 'agent.first_name':
                return [(string) (preg_split('/\s+/', trim((string) ($agent?->name ?? '')))[0] ?? ''), null];
            case 'company.name':
                return [(string) config('vetdentistry.company.name', ''), null];
            case 'today':
                return [Carbon::now('Asia/Manila')->format('F j, Y'), null];
            case 'keap.contact_id':
            case 'keap.tags':
                return self::keap($key, $t);
            case 'course.list':
            case 'course.missing':
                return self::course($key, $t);
        }

        return ['', null];
    }

    private static function keap(string $key, VdSupportTicket $t): array
    {
        if (! KeapClient::configured()) {
            return ['', 'Keap is not connected (Settings).'];
        }
        try {
            $client = KeapClient::make();
            $id = (string) $t->keapContactId;
            if ($id === '') {
                $found = $client->findByEmail((string) $t->customerEmail);
                $id = (string) ($found[0]['id'] ?? '');
                if ($id !== '') {
                    $t->forceFill(['keapContactId' => $id])->save();
                }
            }
            if ($id === '') {
                return ['', 'No Keap contact has ' . $t->customerEmail . '.'];
            }
            if ($key === 'keap.contact_id') {
                return [$id, null];
            }

            return [implode(', ', array_filter(array_column($client->contactTags($id), 'name'))), null];
        } catch (\Throwable $e) {
            return ['', 'Keap: ' . $e->getMessage()];
        }
    }

    private static function course(string $key, VdSupportTicket $t): array
    {
        if (! SupportCourse::site()) {
            return ['', 'No course site is connected.'];
        }
        try {
            $data = SupportCourse::lookup((string) $t->customerEmail);
            if (empty($data['found'])) {
                return ['', 'The course site has no account for ' . $t->customerEmail . '.'];
            }
            $want = $key === 'course.list';
            $titles = array_column(array_filter($data['courses'] ?? [], fn ($c) => (bool) $c['access'] === $want), 'title');

            return [$titles ? implode(', ', $titles) : ($want ? 'none yet' : 'none'), null];
        } catch (\Throwable $e) {
            return ['', 'Course site: ' . $e->getMessage()];
        }
    }
}
