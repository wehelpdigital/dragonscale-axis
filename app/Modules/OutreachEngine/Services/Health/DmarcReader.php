<?php

namespace App\Modules\OutreachEngine\Services\Health;

use App\Modules\OutreachEngine\Models\OutreachDmarcReport;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\ImapClientService;
use App\Modules\OutreachEngine\Services\Mailbox;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * DMARC aggregate reports, read (2026-12-24, Sender health): every day Google, Microsoft, Yahoo
 * and others send the address in a domain's DMARC record (rua=) a report of the domain's email
 * they saw: how many, from which servers, and whether SPF and DKIM passed and lined up with the
 * From domain. They still go to the Inbox's Trash (Services\Inbox\DmarcReports); their attachment
 * (a .zip, a .gz or the XML itself) is read here as they come in, and the ones that came before
 * are read again from the mailbox, a few at a time (backfill).
 *
 * A source (a sending server) is "yours" when any of its email passed SPF or DKIM: what fails from
 * a server that never passes is someone else sending as the domain (or a service not set up), and
 * is shown apart, not counted against the mailbox.
 */
class DmarcReader
{
    /** Bytes one report may unpack to (a zip bomb stops here). */
    const MAX_XML_BYTES = 5242880;

    /** Reports of one mailbox read again from the mailbox per run. */
    const BACKFILL_PER_RUN = 8;

    /** How far back the reports already in the Trash are read again. */
    const BACKFILL_DAYS = 30;

    /**
     * The XML of an attachment, unpacked: a .zip (the first .xml in it), a .gz, or XML as it is.
     * Null when it is not a DMARC report.
     */
    public static function unpack(string $bytes, string $name = '', string $mime = ''): ?string
    {
        if ($bytes === '') {
            return null;
        }

        $xml = null;

        if (strncmp($bytes, "PK\x03\x04", 4) === 0) {
            $xml = self::unzip($bytes);
        } elseif (strncmp($bytes, "\x1f\x8b", 2) === 0) {
            $out = @gzdecode($bytes, self::MAX_XML_BYTES);
            $xml = $out === false ? null : $out;
        } elseif (stripos(ltrim(substr($bytes, 0, 300)), '<') === 0) {
            $xml = strlen($bytes) <= self::MAX_XML_BYTES ? $bytes : null;
        }

        return $xml !== null && stripos($xml, '<feedback') !== false ? $xml : null;
    }

    /** The first .xml file of a zip, read through its central directory (stored or deflated). */
    protected static function unzip(string $zip): ?string
    {
        $end = strrpos($zip, "PK\x05\x06");
        if ($end === false || strlen($zip) < $end + 22) {
            return null;
        }

        $eocd = unpack('vdisk/vstartDisk/vhere/ventries/Vsize/Voffset', substr($zip, $end + 4, 16));
        $at = (int) $eocd['offset'];

        for ($i = 0; $i < min(20, (int) $eocd['entries']); $i++) {
            if (substr($zip, $at, 4) !== "PK\x01\x02") {
                return null;
            }

            $entry = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLength/vextraLength/vcommentLength/vdiskStart/vinternal/Vexternal/Vlocal',
                substr($zip, $at + 4, 42));
            $name = substr($zip, $at + 46, (int) $entry['nameLength']);
            $at += 46 + (int) $entry['nameLength'] + (int) $entry['extraLength'] + (int) $entry['commentLength'];

            if (!preg_match('/\.xml$/i', $name) || (int) $entry['size'] > self::MAX_XML_BYTES) {
                continue;
            }

            $local = (int) $entry['local'];
            if (substr($zip, $local, 4) !== "PK\x03\x04") {
                return null;
            }

            $head = unpack('vnameLength/vextraLength', substr($zip, $local + 26, 4));
            $data = substr($zip, $local + 30 + (int) $head['nameLength'] + (int) $head['extraLength'], (int) $entry['compressed']);

            if ((int) $entry['method'] === 0) {
                return $data;
            }

            if ((int) $entry['method'] === 8) {
                $out = @gzinflate($data, self::MAX_XML_BYTES);

                return $out === false ? null : $out;
            }

            return null;
        }

        return null;
    }

    /**
     * One report's XML, read: null when it is not one.
     *
     * @return array{reporter: string, reportId: string, domain: string, begin: ?Carbon, end: ?Carbon, policy: ?string,
     *   messages: int, passed: int, dkimAligned: int, spfAligned: int, sources: array}|null
     */
    public static function parse(string $xml): ?array
    {
        // a default namespace (DMARCbis reports) would hide every element from SimpleXML's names
        $xml = (string) preg_replace('/\sxmlns(:\w+)?="[^"]*"/', '', $xml);
        $xml = (string) preg_replace('/<(\/?)\w+:(\w+)/', '<$1$2', $xml);

        $previous = libxml_use_internal_errors(true);
        try {
            $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        } catch (\Throwable $e) {
            $doc = false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (!$doc || strtolower($doc->getName()) !== 'feedback') {
            return null;
        }

        $meta = $doc->report_metadata;
        $reporter = strtolower(trim((string) $meta->org_name));
        $reportId = trim((string) $meta->report_id);
        $domain = strtolower(trim((string) $doc->policy_published->domain));

        if ($reportId === '' || $domain === '') {
            return null;
        }

        $begin = (int) $meta->date_range->begin;
        $end = (int) $meta->date_range->end;
        $bySource = [];
        $messages = $passed = $dkim = $spf = 0;

        foreach ($doc->record as $record) {
            $row = $record->row;
            $count = max(0, (int) $row->count);
            $ip = trim((string) $row->source_ip);
            $eval = $row->policy_evaluated;
            $dkimOk = strtolower(trim((string) $eval->dkim)) === 'pass';
            $spfOk = strtolower(trim((string) $eval->spf)) === 'pass';

            $messages += $count;
            $passed += ($dkimOk || $spfOk) ? $count : 0;
            $dkim += $dkimOk ? $count : 0;
            $spf += $spfOk ? $count : 0;

            $key = $ip . '|' . ($dkimOk ? 1 : 0) . ($spfOk ? 1 : 0);
            if (!isset($bySource[$key])) {
                $bySource[$key] = [
                    'ip' => $ip, 'count' => 0, 'dkim' => $dkimOk, 'spf' => $spfOk,
                    'disposition' => strtolower(trim((string) $eval->disposition)) ?: 'none',
                    'from' => strtolower(trim((string) $record->identifiers->header_from)),
                ];
            }
            $bySource[$key]['count'] += $count;
        }

        return [
            'reporter' => mb_substr($reporter !== '' ? $reporter : 'unknown', 0, 190),
            'reportId' => mb_substr($reportId, 0, 190),
            'domain' => mb_substr($domain, 0, 190),
            'begin' => $begin > 0 ? Carbon::createFromTimestamp($begin)->timezone('Asia/Manila') : null,
            'end' => $end > 0 ? Carbon::createFromTimestamp($end)->timezone('Asia/Manila') : null,
            'policy' => mb_substr(strtolower(trim((string) $doc->policy_published->p)), 0, 20) ?: null,
            'messages' => $messages,
            'passed' => $passed,
            'dkimAligned' => $dkim,
            'spfAligned' => $spf,
            'sources' => array_slice(array_values($bySource), 0, 200),
        ];
    }

    /**
     * Keep the reports an email carried (its unpacked XMLs). With none, the email is noted as
     * holding no report, so it is never read again. Returns how many reports were kept.
     */
    public static function store(int $userId, ?OutreachInboundMessage $row, string $mailbox, array $xmls): int
    {
        if (!OutreachDmarcReport::tableExists()) {
            return 0;
        }

        $kept = 0;

        foreach (array_slice($xmls, 0, 5) as $xml) {
            $report = is_string($xml) ? self::parse($xml) : null;
            if (!$report) {
                continue;
            }

            try {
                OutreachDmarcReport::query()->updateOrCreate(
                    ['usersId' => $userId, 'reporter' => $report['reporter'], 'reportId' => $report['reportId']],
                    [
                        'inboundId' => $row ? (int) $row->id : null, 'mailbox' => $mailbox ?: null, 'state' => OutreachDmarcReport::STATE_READ,
                        'domain' => $report['domain'], 'beginAt' => $report['begin'], 'endAt' => $report['end'], 'policy' => $report['policy'],
                        'messages' => $report['messages'], 'passed' => $report['passed'], 'dkimAligned' => $report['dkimAligned'],
                        'spfAligned' => $report['spfAligned'], 'sources' => $report['sources'], 'delete_status' => 'active',
                    ]
                );
                $kept++;
            } catch (\Throwable $e) {
                Log::warning('[OutreachEngine] Keeping a DMARC report failed: ' . $e->getMessage());
            }
        }

        if ($kept === 0 && $row) {
            self::mark($userId, $row, $mailbox, OutreachDmarcReport::STATE_NONE);
        }

        return $kept;
    }

    /** Note that an email was looked at and held no report (none) or could not be read again (missing). */
    protected static function mark(int $userId, OutreachInboundMessage $row, string $mailbox, string $state): void
    {
        try {
            OutreachDmarcReport::query()->updateOrCreate(
                ['usersId' => $userId, 'reporter' => '', 'reportId' => 'inbound:' . $row->id],
                ['inboundId' => (int) $row->id, 'mailbox' => $mailbox ?: null, 'state' => $state, 'delete_status' => 'active']
            );
        } catch (\Throwable $e) {
            // looked at again next time
        }
    }

    /**
     * Read again, from the mailbox, the reports that came before they were read (each one once).
     * Returns how many emails were looked at.
     */
    public static function backfill(Mailbox $mailbox, ?ImapClientService $imap = null): int
    {
        if (!OutreachDmarcReport::tableExists() || !$mailbox->imapReady()) {
            return 0;
        }

        $userId = (int) $mailbox->base->usersId;
        $senders = OutreachLead::query()->forUser($userId)->where('emailSource', OutreachLead::SOURCE_DMARC)->pluck('id')->all();

        if (!$senders) {
            return 0;
        }

        $rows = OutreachInboundMessage::query()->forUser($userId)->whereIn('leadId', $senders)
            ->where('mailbox', $mailbox->key)->whereNotNull('messageUid')
            ->where('created_at', '>=', Carbon::now('Asia/Manila')->subDays(self::BACKFILL_DAYS))
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('outreach_dmarc_reports')->whereColumn('outreach_dmarc_reports.inboundId', 'outreach_inbound_messages.id');
            })
            ->orderByDesc('id')->limit(self::BACKFILL_PER_RUN)->get();

        if ($rows->isEmpty()) {
            return 0;
        }

        $imap = $imap ?? new ImapClientService($mailbox->settings);
        $prefix = $mailbox->uidPrefix();

        foreach ($rows as $row) {
            $uid = (string) $row->messageUid;
            if ($prefix !== '' && strncmp($uid, $prefix, strlen($prefix)) === 0) {
                $uid = substr($uid, strlen($prefix));
            }
            $uid = explode('#', $uid)[0];

            $mail = ctype_digit($uid) ? $imap->fetchOne('inbox', $uid) : null;
            $same = $mail && (empty($row->messageId) || empty($mail['messageId']) || trim((string) $mail['messageId']) === trim((string) $row->messageId))
                && (empty($row->uidValidity) || empty($mail['uidValidity']) || (string) $mail['uidValidity'] === (string) $row->uidValidity);

            if (!$mail && $imap->lastError() !== null) {
                break;   // the mailbox could not be read just now: the next run tries again
            }

            if (!$same) {
                // the mailbox was renumbered, or the email is gone: not read again
                self::mark($userId, $row, $mailbox->key, OutreachDmarcReport::STATE_MISSING);
                continue;
            }

            self::store($userId, $row, $mailbox->key, (array) ($mail['reports'] ?? []));
        }

        return $rows->count();
    }

    /**
     * What the receivers reported about a domain over the last $days days.
     *
     * @return array{reports: int, messages: int, ours: int, oursPassed: int, rate: ?float, dkimRate: ?float, spfRate: ?float,
     *   reporters: array, ourIps: string[], strangers: array, lastAt: ?string}
     */
    public static function summary(int $userId, string $domain, int $days = 14): array
    {
        $out = ['reports' => 0, 'messages' => 0, 'ours' => 0, 'oursPassed' => 0, 'rate' => null, 'dkimRate' => null, 'spfRate' => null,
            'reporters' => [], 'ourIps' => [], 'strangers' => [], 'lastAt' => null];

        if ($domain === '' || !OutreachDmarcReport::tableExists()) {
            return $out;
        }

        $since = Carbon::now('Asia/Manila')->subDays($days);
        $reports = OutreachDmarcReport::query()->active()->forUser($userId)->where('state', OutreachDmarcReport::STATE_READ)
            ->where('domain', strtolower($domain))
            ->where(function ($q) use ($since) {
                $q->where('endAt', '>=', $since)->orWhere(function ($w) use ($since) {
                    $w->whereNull('endAt')->where('created_at', '>=', $since);
                });
            })
            ->orderByDesc('endAt')->limit(500)->get();

        if ($reports->isEmpty()) {
            return $out;
        }

        // a server is ours when any of its email passed somewhere in these reports
        $passes = [];
        foreach ($reports as $report) {
            foreach ((array) $report->sources as $s) {
                if (!empty($s['dkim']) || !empty($s['spf'])) {
                    $passes[(string) ($s['ip'] ?? '')] = ($passes[(string) ($s['ip'] ?? '')] ?? 0) + (int) ($s['count'] ?? 0);
                }
            }
        }

        $dkim = $spf = 0;
        $strangers = [];
        $reporters = [];

        foreach ($reports as $report) {
            $name = (string) $report->reporter;
            $reporters[$name] = $reporters[$name] ?? ['name' => self::reporterName($name), 'messages' => 0, 'passed' => 0];
            $out['reports']++;

            foreach ((array) $report->sources as $s) {
                $ip = (string) ($s['ip'] ?? '');
                $count = (int) ($s['count'] ?? 0);
                $ok = !empty($s['dkim']) || !empty($s['spf']);
                $out['messages'] += $count;

                if (!isset($passes[$ip])) {
                    $strangers[$ip] = ($strangers[$ip] ?? 0) + $count;
                    continue;
                }

                $out['ours'] += $count;
                $out['oursPassed'] += $ok ? $count : 0;
                $dkim += !empty($s['dkim']) ? $count : 0;
                $spf += !empty($s['spf']) ? $count : 0;
                $reporters[$name]['messages'] += $count;
                $reporters[$name]['passed'] += $ok ? $count : 0;
            }
        }

        arsort($passes);
        arsort($strangers);
        $out['ourIps'] = array_slice(array_keys($passes), 0, 4);
        $out['strangers'] = array_map(function ($ip, $n) {
            return ['ip' => $ip, 'count' => $n];
        }, array_slice(array_keys($strangers), 0, 5), array_slice(array_values($strangers), 0, 5));
        $out['reporters'] = array_values(array_filter($reporters, function ($r) {
            return $r['messages'] > 0;
        }));
        usort($out['reporters'], function ($a, $b) {
            return $b['messages'] <=> $a['messages'];
        });
        if ($out['ours'] > 0) {
            $out['rate'] = round(100 * $out['oursPassed'] / $out['ours'], 1);
            $out['dkimRate'] = round(100 * $dkim / $out['ours'], 1);
            $out['spfRate'] = round(100 * $spf / $out['ours'], 1);
        }
        $last = $reports->first();
        $out['lastAt'] = $last && $last->endAt ? $last->endAt->format('M j') : null;

        return $out;
    }

    /** "google.com" as people say it. */
    public static function reporterName(string $org): string
    {
        $org = strtolower(trim($org));
        $known = ['google.com' => 'Google (Gmail)', 'microsoft' => 'Microsoft (Outlook)', 'outlook.com' => 'Microsoft (Outlook)',
            'yahoo' => 'Yahoo', 'zoho' => 'Zoho', 'mail.ru' => 'Mail.ru', 'comcast' => 'Comcast', 'apple' => 'Apple (iCloud)'];

        foreach ($known as $hint => $name) {
            if (str_contains($org, $hint)) {
                return $name;
            }
        }

        return $org !== '' ? $org : 'unknown';
    }
}
