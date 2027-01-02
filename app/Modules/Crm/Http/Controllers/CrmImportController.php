<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmContactCompany;
use App\Modules\Crm\Models\CrmContactTag;
use App\Modules\Crm\Models\CrmTag;
use App\Modules\Crm\Services\Crm;
use App\Modules\Crm\Services\CrmCollector;
use App\Modules\Crm\Services\CrmContacts;
use App\Modules\Crm\Services\CrmQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CRM > Contacts > Import / Export (2027-01-02). A CSV file in: its columns matched to the
 * details (guessed from the headers, changeable), the companies and tags to give everyone, and
 * what to do with an address that is a contact already (leave it, fill what is empty, or write
 * over). Then each new address is brought up to date from Lead Finder. Out: the contacts the
 * filters show (or the ticked ones) with their companies, tags, email status and custom fields.
 */
class CrmImportController extends Controller
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_ROWS = 20000;

    public const DUPLICATES = ['skip', 'fill', 'overwrite'];

    /** Header words => where the column goes. */
    private const GUESS = [
        'email' => ['email', 'e-mail', 'email address', 'e-mail address', 'mail', 'emailaddress'],
        'name' => ['name', 'full name', 'fullname', 'contact', 'contact name', 'contact person', 'person'],
        'firstName' => ['first name', 'firstname', 'first', 'given name', 'fname'],
        'lastName' => ['last name', 'lastname', 'last', 'surname', 'family name', 'lname'],
        'businessName' => ['business', 'business name', 'company', 'company name', 'organization', 'organisation', 'store', 'shop'],
        'jobTitle' => ['job title', 'title', 'position', 'role', 'designation'],
        'phone' => ['phone', 'phone number', 'mobile', 'mobile number', 'cell', 'contact number', 'telephone', 'tel'],
        'website' => ['website', 'web site', 'site', 'url', 'web'],
        'address' => ['address', 'street', 'street address'],
        'town' => ['town', 'city', 'municipality', 'city/municipality'],
        'province' => ['province', 'state', 'region'],
        'country' => ['country'],
        'category' => ['category', 'kind of business', 'industry', 'type'],
        'tags' => ['tags', 'tag', 'labels', 'label'],
        'companies' => ['companies', 'our company', 'brand'],
    ];

    private function json(bool $ok, string $message, array $data = [], int $code = 200)
    {
        return response()->json(['success' => $ok, 'message' => $message, 'data' => $data], $ok ? $code : ($code === 200 ? 422 : $code));
    }

    private static function dir(): string
    {
        return storage_path('app/crm-imports');
    }

    private static function path(string $token): ?string
    {
        if (! preg_match('/^[A-Za-z0-9]{32}$/', $token)) {
            return null;
        }
        $path = self::dir() . '/u' . (int) Auth::id() . '-' . $token . '.csv';

        return is_file($path) ? $path : null;
    }

    // ==================== in ====================

    public function preview(Request $request)
    {
        if (! Crm::installed()) {
            return $this->json(false, 'The CRM is not set up yet.', [], 503);
        }
        $file = $request->file('file');
        if (! $file || ! $file->isValid()) {
            return $this->json(false, 'Pick a CSV file.');
        }
        if ($file->getSize() > self::MAX_BYTES) {
            return $this->json(false, 'The file can be 5 MB at most.');
        }
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($ext, ['csv', 'txt', 'tsv'], true)) {
            return $this->json(false, 'Pick a .csv file (in Excel or Google Sheets: File > Download / Save as > CSV).');
        }

        File::ensureDirectoryExists(self::dir());
        foreach (glob(self::dir() . '/*.csv') ?: [] as $old) {
            if (filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
        $token = Str::random(32);
        $path = self::dir() . '/u' . (int) Auth::id() . '-' . $token . '.csv';
        $text = self::utf8((string) file_get_contents($file->getRealPath()));
        file_put_contents($path, $text);

        [$header, $rows, $total] = self::read($path, 5);
        if (! $header) {
            @unlink($path);

            return $this->json(false, 'The file has no rows.');
        }
        if ($total > self::MAX_ROWS) {
            @unlink($path);

            return $this->json(false, 'The file has ' . number_format($total) . ' rows: one import takes ' . number_format(self::MAX_ROWS) . ' at most. Split it.');
        }

        $fields = Crm::fields();
        $guess = [];
        foreach ($header as $i => $h) {
            $guess[$i] = self::guess((string) $h, $fields);
        }

        return $this->json(true, 'ok', [
            'token' => $token, 'header' => $header, 'sample' => $rows, 'total' => $total, 'guess' => $guess,
            'targets' => self::targets($fields),
        ]);
    }

    /** Where a column may go: [value, label]. */
    private static function targets($fields): array
    {
        $out = [['value' => '', 'label' => '- Leave out -'], ['value' => 'name', 'label' => 'Full name (split into first and last)']];
        foreach (CrmContacts::STANDARD as $k => [$label]) {
            $out[] = ['value' => $k, 'label' => $label];
        }
        foreach ($fields as $f) {
            $out[] = ['value' => 'fields.' . $f->fieldKey, 'label' => $f->label . ' (custom field)'];
        }
        $out[] = ['value' => 'tags', 'label' => 'Tags (separated by commas; new ones are made)'];
        $out[] = ['value' => 'companies', 'label' => 'Our companies (their names, separated by commas)'];

        return $out;
    }

    private static function guess(string $header, $fields): string
    {
        $h = mb_strtolower(trim(preg_replace('/[_\s]+/u', ' ', $header)));
        foreach (self::GUESS as $to => $words) {
            if (in_array($h, $words, true)) {
                return $to;
            }
        }
        foreach ($fields as $f) {
            if ($h === mb_strtolower($f->label) || $h === $f->fieldKey || str_replace(' ', '_', $h) === $f->fieldKey) {
                return 'fields.' . $f->fieldKey;
            }
        }

        return '';
    }

    public function import(Request $request)
    {
        if (! Crm::installed()) {
            return $this->json(false, 'The CRM is not set up yet.', [], 503);
        }
        $path = self::path((string) $request->input('token'));
        if (! $path) {
            return $this->json(false, 'The file is gone (an hour or more passed, or it was imported). Pick it again.');
        }
        $map = $request->input('map', []);
        $map = is_string($map) ? (json_decode($map, true) ?: []) : (array) $map;
        $valid = array_column(self::targets(Crm::fields()), 'value');
        $map = array_filter(array_map(fn ($v) => in_array((string) $v, $valid, true) ? (string) $v : '', $map));
        if (! $map) {
            return $this->json(false, 'Match at least one column.');
        }
        $targets = array_values($map);
        if (! array_intersect($targets, ['email', 'name', 'firstName', 'lastName', 'businessName', 'phone'])) {
            return $this->json(false, 'Match the email, a name, the business or the phone column.');
        }
        $dup = in_array($request->input('duplicates'), self::DUPLICATES, true) ? (string) $request->input('duplicates') : 'fill';
        $companies = array_values(array_filter((array) $request->input('companies', []), fn ($k) => Crm::company((string) $k) !== null));
        $tagIds = CrmTag::active()->whereIn('id', array_map('intval', (array) $request->input('tags', [])))->pluck('id')->map(fn ($v) => (int) $v)->all();
        $by = Auth::id();

        [$header, $rows] = self::read($path, self::MAX_ROWS);
        $out = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'problems' => []];
        $emails = [];
        $tagByName = CrmTag::active()->get(['id', 'name'])->mapWithKeys(fn ($t) => [mb_strtolower($t->name) => (int) $t->id])->all();
        $companyByName = [];
        foreach (Crm::companies() as $key => $c) {
            $companyByName[mb_strtolower($c['name'])] = $key;
            $companyByName[mb_strtolower($key)] = $key;
        }
        $seen = [];

        foreach ($rows as $n => $row) {
            $line = $n + 2;
            $data = [];
            $rowTags = $tagIds;
            $rowCompanies = $companies;
            foreach ($map as $i => $to) {
                $v = trim((string) ($row[(int) $i] ?? ''));
                if ($v === '') {
                    continue;
                }
                if ($to === 'name') {
                    $parts = preg_split('/\s+/u', $v);
                    $data['lastName'] = count($parts) > 1 ? array_pop($parts) : ($data['lastName'] ?? '');
                    $data['firstName'] = implode(' ', $parts);
                } elseif ($to === 'tags') {
                    foreach (array_filter(array_map('trim', preg_split('/[,;|]/u', $v))) as $t) {
                        $t = mb_substr($t, 0, 60);
                        if (! isset($tagByName[mb_strtolower($t)])) {
                            $new = CrmTag::create(['name' => $t, 'color' => CrmTag::COLORS[count($tagByName) % count(CrmTag::COLORS)],
                                'tagOrder' => (int) CrmTag::max('tagOrder') + 1, 'createdBy' => $by, 'delete_status' => 'active']);
                            $tagByName[mb_strtolower($t)] = (int) $new->id;
                        }
                        $rowTags[] = $tagByName[mb_strtolower($t)];
                    }
                } elseif ($to === 'companies') {
                    foreach (array_filter(array_map('trim', preg_split('/[,;|]/u', $v))) as $cn) {
                        if (isset($companyByName[mb_strtolower($cn)])) {
                            $rowCompanies[] = $companyByName[mb_strtolower($cn)];
                        }
                    }
                } elseif (str_starts_with($to, 'fields.')) {
                    $data['fields'][substr($to, 7)] = $v;
                } else {
                    $data[$to] = $v;
                }
            }
            if (! array_filter($data, fn ($v) => is_array($v) ? (bool) array_filter($v) : trim((string) $v) !== '')) {
                continue; // an empty row
            }
            $email = isset($data['email']) ? mb_strtolower(trim($data['email'])) : '';
            if ($email !== '' && isset($seen[$email])) {
                $out['skipped']++;
                continue; // the same address twice in the file
            }
            if ($email !== '') {
                $seen[$email] = true;
            }

            $existing = $email !== '' ? CrmContact::active()->where('email', $email)->first() : null;
            try {
                if ($existing) {
                    if ($dup === 'skip') {
                        $saved = $existing;
                        $out['skipped']++;
                    } else {
                        if ($dup === 'fill') {
                            foreach ($data as $k => $v) {
                                if ($k === 'fields') {
                                    $now = (array) ($existing->fields ?? []);
                                    $data['fields'] = array_merge($v, array_filter($now, fn ($x) => $x !== null && $x !== ''));
                                } elseif ($k !== 'email' && trim((string) $existing->{$k}) !== '') {
                                    unset($data[$k]);
                                }
                            }
                        } elseif (isset($data['fields'])) {
                            $data['fields'] = array_merge((array) ($existing->fields ?? []), $data['fields']);
                        }
                        [$saved, $errors] = CrmContacts::save($data, $existing, $by, CrmContact::SOURCE_IMPORT);
                        if (! $saved) {
                            $out['failed']++;
                            $out['problems'][] = 'Row ' . $line . ': ' . (reset($errors) ?: 'not saved');
                            continue;
                        }
                        $out['updated']++;
                    }
                } else {
                    [$saved, $errors] = CrmContacts::save($data, null, $by, CrmContact::SOURCE_IMPORT);
                    if (! $saved) {
                        $out['failed']++;
                        $out['problems'][] = 'Row ' . $line . ': ' . (reset($errors) ?: 'not saved');
                        continue;
                    }
                    $out['created']++;
                    if ($saved->email) {
                        $emails[] = $saved->email;
                    }
                }
                foreach (array_unique($rowCompanies) as $key) {
                    CrmContacts::addCompany($saved, $key, 'import', $by);
                }
                foreach (array_unique($rowTags) as $tagId) {
                    CrmContacts::addTag($saved, (int) $tagId, 'import', $by);
                }
            } catch (\Throwable $e) {
                Log::warning('[CRM] Import row ' . $line . ' failed: ' . $e->getMessage());
                $out['failed']++;
                $out['problems'][] = 'Row ' . $line . ': could not be saved.';
            }
        }
        @unlink($path);

        // what Lead Finder knows about the new addresses (opens, replies, bounces, its companies)
        if ($emails && CrmCollector::leadFinderThere()) {
            try {
                $collector = new CrmCollector();
                foreach (array_chunk($emails, 150) as $chunk) {
                    $collector->collect($chunk, false);
                }
            } catch (\Throwable $e) {
                Log::info('[CRM] The imported contacts were not brought up to date from Lead Finder now: ' . $e->getMessage());
            }
        }

        $msg = $out['created'] . ' added, ' . $out['updated'] . ' changed, ' . $out['skipped'] . ' left as they were' . ($out['failed'] ? ', ' . $out['failed'] . ' not saved' : '') . '.';
        $out['problems'] = array_slice($out['problems'], 0, 20);

        return $this->json(true, $msg, $out);
    }

    /** The file as rows: [header, rows (up to $limit), how many rows]. */
    private static function read(string $path, int $limit): array
    {
        $fh = fopen($path, 'r');
        if (! $fh) {
            return [[], [], 0];
        }
        $first = (string) fgets($fh);
        rewind($fh);
        $delim = ',';
        foreach (["\t", ';'] as $d) {
            if (substr_count($first, $d) > substr_count($first, $delim)) {
                $delim = $d;
            }
        }
        $header = null;
        $rows = [];
        $total = 0;
        while (($row = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            if ($header === null) {
                $header = array_map(fn ($h) => mb_substr(trim((string) $h), 0, 80), $row);
                continue;
            }
            $total++;
            if (count($rows) < $limit) {
                $rows[] = array_map(fn ($v) => mb_substr((string) $v, 0, 2000), $row);
            }
        }
        fclose($fh);

        return [$header ?: [], $rows, $total];
    }

    /** The file's text as UTF-8 (a BOM taken off; Excel's Windows-1252 turned into UTF-8). */
    private static function utf8(string $text): string
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        } elseif (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF")) {
            $text = mb_convert_encoding(substr($text, 2), 'UTF-8', str_starts_with($text, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        return $text;
    }

    // ==================== out ====================

    /** The addresses on Lead Finder's do-not-email list: [email => true]. */
    private static function blocked(array $emails): array
    {
        try {
            return $emails && \Illuminate\Support\Facades\Schema::hasTable('outreach_suppressions')
                ? \App\Modules\OutreachEngine\Models\OutreachSuppression::query()->active()->blocking()->whereIn('email', $emails)->pluck('email')
                    ->map(fn ($e) => mb_strtolower($e))->flip()->map(fn () => true)->all()
                : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function export(Request $request)
    {
        abort_unless(Crm::installed(), 503);
        $f = $request->query('f', []);
        $f = is_string($f) ? (json_decode($f, true) ?: []) : (array) $f;
        $f = CrmQuery::clean($f);
        $ids = array_values(array_filter(array_map('intval', (array) $request->query('ids', []))));
        $q = $ids ? CrmContact::query()->active()->whereIn('id', $ids) : CrmQuery::build($f);
        $fields = Crm::fields();
        $tags = CrmTag::pluck('name', 'id')->all();
        $companies = array_map(fn ($c) => $c['name'], Crm::companies());
        $cell = function ($v) {
            $v = (string) $v;

            // a cell that starts like a formula is kept as words in Excel
            return $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $v : $v;
        };
        $date = fn ($d) => $d ? $d->timezone('Asia/Manila')->format('Y-m-d H:i') : '';

        $name = 'crm-contacts-' . now('Asia/Manila')->format('Y-m-d-His') . '.csv';

        return new StreamedResponse(function () use ($q, $fields, $tags, $companies, $cell, $date) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $head = array_map(fn ($v) => $v[0], CrmContacts::STANDARD);
            fputcsv($out, array_merge(array_values($head), ['Our companies', 'Tags', 'Email status', 'Can be emailed', 'Source', 'Opens', 'Replies', 'Emails sent',
                'Last emailed', 'Last opened', 'Last replied', 'Added'], $fields->pluck('label')->all()), ',', '"', '');
            $q->orderBy('id')->chunkById(500, function ($contacts) use ($out, $fields, $tags, $companies, $cell, $date) {
                $ids = $contacts->pluck('id')->all();
                $cc = CrmContactCompany::whereIn('contactId', $ids)->get(['contactId', 'businessKey'])->groupBy('contactId');
                $ct = CrmContactTag::whereIn('contactId', $ids)->get(['contactId', 'tagId'])->groupBy('contactId');
                $blocked = self::blocked($contacts->pluck('email')->filter()->map(fn ($e) => mb_strtolower($e))->all());
                foreach ($contacts as $c) {
                    $why = ! $c->email ? 'no email' : ($c->doNotEmail ? 'Do not email' : ($c->emailStatus === 'bounced' ? 'bounced'
                        : (isset($blocked[mb_strtolower($c->email)]) ? 'on Lead Finder\'s do-not-email list' : null)));
                    $row = [];
                    foreach (array_keys(CrmContacts::STANDARD) as $k) {
                        $row[] = $cell($c->{$k});
                    }
                    $row[] = $cell(implode('; ', ($cc[$c->id] ?? collect())->map(fn ($x) => $companies[$x->businessKey] ?? $x->businessKey)->all()));
                    $row[] = $cell(implode('; ', ($ct[$c->id] ?? collect())->map(fn ($x) => $tags[$x->tagId] ?? '')->filter()->all()));
                    $row[] = CrmContact::STATUSES[$c->emailStatus] ?? $c->emailStatus;
                    $row[] = $why === null ? 'Yes' : $cell('No: ' . $why);
                    $row[] = CrmContact::SOURCES[$c->source] ?? $c->source;
                    $row[] = (int) $c->opens;
                    $row[] = (int) $c->replies;
                    $row[] = (int) $c->emailsSent;
                    $row[] = $date($c->lastEmailedAt);
                    $row[] = $date($c->lastOpenedAt);
                    $row[] = $date($c->lastRepliedAt);
                    $row[] = $date($c->created_at);
                    $vals = (array) ($c->fields ?? []);
                    foreach ($fields as $fl) {
                        $v = $vals[$fl->fieldKey] ?? '';
                        $row[] = $cell(is_bool($v) ? ($v ? 'Yes' : 'No') : (is_array($v) ? implode('; ', $v) : $v));
                    }
                    fputcsv($out, $row, ',', '"', '');
                }
            });
            fclose($out);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
