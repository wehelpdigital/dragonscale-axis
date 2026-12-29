<?php

namespace App\Modules\SeoManager\Support;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoKeywordPosition;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Plans\PlanDrafts;
use App\Modules\SeoManager\Services\Plans\PlanNotes;
use App\Modules\SeoManager\Services\Plans\TaskGroups;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * The problems, the Tracked keywords list and the action plan as CSV files, with everything needed to fix
 * each row by hand or to hand the file to an AI: the problem and its evidence, the change to
 * make and how, the page as the last check read it, and a "Brief for an AI" cell that says it
 * all in a few lines. Every page of the list, not only the one on screen.
 *
 * UTF-8 with a BOM (so Excel reads it as UTF-8), RFC 4180 quoting, line breaks kept inside a
 * cell, and a text cell a spreadsheet would run as a formula (= + - @) starts with an apostrophe.
 */
final class SeoExport
{
    const MAX_ROWS = 20000;

    const SEVERITY = ['critical' => 'Critical', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];
    const CATEGORY = [
        'technical' => 'Technical', 'content' => 'Content', 'links' => 'Links', 'schema' => 'Structured data', 'social' => 'Social sharing',
        'search' => 'Google search', 'visitors' => 'Visitors', 'keywords' => 'Keywords', 'growth' => 'Growth ideas',
    ];
    const STATUS = [
        SeoIssue::OPEN => 'Open', SeoIssue::MANUAL => 'To do by hand', SeoIssue::APPLIED => 'Changed on the page by DS AXIS',
        SeoIssue::DONE => 'Done by hand', SeoIssue::GONE => 'Gone (the last check did not find it)', SeoIssue::DISMISSED => 'Dismissed',
    ];
    const FIELD = ['title' => 'Page title', 'description' => 'Meta description'];
    const AIM = ['title' => '50-60 characters, at most 60, the main search phrase first', 'description' => '140-155 characters, at most 155, answers the search and invites the click'];
    const OWNER = 'Special note from the owner (follow it, also where it differs from the above): ';
    const BY = ['rule' => 'Cut to length by a rule', 'ai' => 'Written by the AI', 'you' => 'Written by you'];

    /** The issue codes whose subject is a search phrase (the rest have none, or an internal one). */
    const SEARCH_CODES = ['striking_distance', 'keyword_leave', 'keyword_not_ranking', 'keyword_wrong_page', 'keyword_dropped', 'keyword_not_in_title', 'keyword_not_in_h1', 'ub_keyword_gap'];

    // ------------------------------------------------------------------ problems

    /** @param Collection $sites the admin's sites keyed by id */
    public static function issues(Builder $q, Collection $sites, string $filename): StreamedResponse
    {
        $header = [
            'Problem ID', 'Site', 'Site address', 'Business', 'Page', 'Search phrase', 'How serious', 'Kind', 'Problem code', 'Problem',
            'Details', 'Evidence', 'Status', 'Who fixes it', 'What to change', 'Now', 'Suggested new value', 'Suggested by', 'Length to aim for',
            'How to fix', 'Rule of thumb', 'Page title (last check)', 'Meta description (last check)', 'H1 (last check)', 'Words on the page',
            'Load time (s)', 'HTTP status', 'Page read on', 'Found on', 'Changed on the page on', 'Closed on', 'Your note for the AI', 'Brief for an AI',
        ];

        return self::stream($filename, $header, function (callable $put) use ($q, $sites) {
            $n = 0;
            $q->chunk(500, function (Collection $rows) use ($put, $sites, &$n) {
                $pages = self::pagesFor($rows->map(fn (SeoIssue $i) => [$i->siteId, $i->url]));
                $notes = PlanNotes::forIssues($rows);
                foreach ($rows as $i) {
                    if ($n++ >= self::MAX_ROWS) {
                        return false;
                    }
                    $put(self::issueRow($i, $sites[$i->siteId] ?? null, $i->url ? ($pages[$i->siteId . '|' . sha1($i->url)] ?? null) : null, $notes[$i->id] ?? null));
                }
            });
        });
    }

    /** @param string|null $note the admin's note for the AI on the thing to do it is in (PlanNotes) */
    public static function issueRow(SeoIssue $i, ?SeoSite $site, ?SeoPage $page, ?string $note = null): array
    {
        $b = $site ? $site->business() : null;
        $business = $b['name'] ?? ($site->businessKey ?? '');
        $search = in_array($i->code, self::SEARCH_CODES, true) ? (string) $i->subject : '';
        $evidence = self::evidence((array) ($i->evidence ?: []));
        $rule = Analyzer::HOW[$i->code] ?? '';
        $how = trim((string) $i->instructions) !== '' ? trim((string) $i->instructions) : $rule;
        $field = self::FIELD[$i->fixField] ?? '';
        $who = $i->fixType === 'auto'
            ? 'DS AXIS can change it (Approve in SEO Manager > Action plan)'
            : 'By hand, in the site\'s own editor or code';
        $sev = self::SEVERITY[$i->severity] ?? (string) $i->severity;
        $kind = self::CATEGORY[$i->category] ?? (string) $i->category;
        $status = self::STATUS[$i->status] ?? (string) $i->status;

        // the brief: the same facts in a few lines, ready to paste into an AI
        $brief = ['Fix this SEO problem on the website ' . ($site ? $site->name . ' (' . $site->url . ')' : '') . ($business !== '' ? ', of the business ' . $business : '') . '.'];
        if ($i->url) {
            $brief[] = 'Page: ' . $i->url;
        }
        if ($search !== '') {
            $brief[] = 'Search phrase: "' . $search . '"';
        }
        $brief[] = 'Problem (' . $sev . ', ' . $kind . '): ' . rtrim((string) $i->title, '. ') . ($i->detail ? '. ' . $i->detail : '');
        if ($evidence !== '') {
            $brief[] = 'Evidence: ' . str_replace("\n", '; ', $evidence);
        }
        if ($field !== '') {
            $brief[] = 'Change the ' . mb_strtolower($field) . ' (' . self::AIM[$i->fixField] . ').';
            $brief[] = 'Now: ' . (trim((string) $i->currentValue) !== '' ? '"' . $i->currentValue . '"' : '(empty)');
            if (trim((string) $i->proposedValue) !== '') {
                $brief[] = 'Suggested: "' . $i->proposedValue . '"';
            }
        }
        if ($how !== '') {
            $brief[] = 'How to fix: ' . $how;
        }
        if ($page) {
            $brief[] = 'The page as the last check read it: ' . self::pageFacts($page) . '.';
        }
        if (!in_array($i->status, [SeoIssue::OPEN, SeoIssue::MANUAL], true)) {
            $brief[] = 'Status: ' . $status . '.';
        }
        if ($note !== null) {
            $brief[] = self::OWNER . $note;
        }

        return [
            $i->id,
            $site->name ?? '',
            $site->url ?? '',
            $business,
            $i->url,
            $search,
            $sev,
            $kind,
            $i->code,
            $i->title,
            $i->detail,
            $evidence,
            $status,
            $who,
            $field,
            $field !== '' ? $i->currentValue : '',
            $i->proposedValue,
            self::BY[$i->proposedBy] ?? '',
            $field !== '' ? self::AIM[$i->fixField] : '',
            $how,
            $rule !== $how ? $rule : '',
            $page->title ?? '',
            $page->metaDescription ?? '',
            $page->h1 ?? '',
            $page->words ?? '',
            $page && $page->loadMs !== null ? round($page->loadMs / 1000, 1) : '',
            $page->httpStatus ?? '',
            $page && $page->checkedAt ? $page->checkedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : '',
            $i->created_at ? $i->created_at->format('Y-m-d') : '',
            $i->appliedAt ? $i->appliedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : '',
            $i->doneAt && $i->status !== SeoIssue::APPLIED ? $i->doneAt->timezone('Asia/Manila')->format('Y-m-d H:i') : '',
            $note,
            implode("\n", $brief),
        ];
    }

    /** An issue's evidence in words, one fact a line. */
    public static function evidence(array $ev): string
    {
        $out = [];
        $list = fn ($v, string $glue) => implode($glue, array_filter(array_map(fn ($x) => is_scalar($x) ? (string) $x : '', (array) $v), 'strlen'));
        $round = fn ($v, int $d = 1) => is_numeric($v) ? (string) round((float) $v, $d) : (string) $v;
        foreach ($ev as $k => $v) {
            if ($v === null || $v === '' || $v === []) {
                continue;
            }
            $line = match ((string) $k) {
                'links' => 'Broken links: ' . implode('; ', array_map(fn ($l) => is_array($l)
                    ? ($l['url'] ?? '') . ' (' . (!empty($l['status']) ? 'answers ' . $l['status'] : 'no answer') . ')'
                    : (string) $l, (array) $v)),
                'files' => 'Files that do not load: ' . implode('; ', array_map(fn ($f) => is_array($f)
                    ? ($f['url'] ?? '') . ' (' . ($f['where'] ?? $f['kind'] ?? 'file') . ', ' . ($f['why'] ?? (!empty($f['status']) ? 'answers ' . $f['status'] : 'no answer')) . ')'
                    : (string) $f, (array) $v)),
                'pages' => 'Pages with the same title: ' . $list($v, '; '),
                'domains' => 'Sites to ask for a link: ' . $list($v, ', '),
                'status' => 'HTTP status: ' . $v,
                'length' => 'Length: ' . $v . ' characters',
                'count' => 'How many: ' . $v,
                'words' => 'Words: ' . $v,
                'ms' => 'Load time: ' . $round((float) $v / 1000) . ' s',
                'canonical' => 'Its canonical tag points to: ' . $v,
                'impressions' => 'Seen on Google: ' . (is_numeric($v) ? number_format((float) $v) : $v) . ' times (28 days)',
                'clicks' => 'Clicks: ' . (is_numeric($v) ? number_format((float) $v) : $v),
                'ctr' => 'Click rate: ' . (is_numeric($v) ? round((float) $v * 100, 1) . '%' : $v),
                'position' => 'Average position on Google: ' . $round($v),
                'before' => 'Before: ' . $round($v),
                'now' => 'Now: ' . $round($v),
                'sessions' => 'Visits: ' . (is_numeric($v) ? number_format((float) $v) : $v),
                'engagementRate' => 'Visits that stayed: ' . (is_numeric($v) ? round((float) $v * 100) . '%' : $v),
                'volume' => 'Searches a month: ' . (is_numeric($v) ? number_format((float) $v) : $v),
                'ranking' => 'Google shows: ' . $v,
                'affected' => 'Pages: ' . implode('; ', array_map(fn ($a) => is_array($a) ? ($a['url'] ?? '') . (!empty($a['note']) ? ' (' . $a['note'] . ')' : '') : (string) $a, (array) $v)),
                'total' => 'How many: ' . $v,
                'schema' => 'Structured data: ' . implode('; ', array_map(fn ($e) => is_array($e) ? ($e['type'] ?? '?') . ' is missing ' . implode(', ', (array) ($e['missing'] ?? [])) : (string) $e, (array) $v)),
                'problems' => implode("\n", array_map('strval', array_filter((array) $v, 'is_scalar'))),
                'fixes' => 'Biggest savings: ' . $list($v, '; '),
                'score' => 'Phone speed score: ' . $v . '/100',
                'lcp' => 'Main content shows after: ' . $round((float) $v / 1000) . ' s (LCP; good is under 2.5 s)',
                'inp' => 'Answers a tap in: ' . (int) $v . ' ms (INP; good is under 200 ms)',
                'cls' => 'Layout shift: ' . $v . ' (CLS; good is under 0.1)',
                'tbt' => 'Blocked by scripts: ' . (int) $v . ' ms (good is under 200 ms)',
                'source' => $v === 'field' ? 'Measured on: real visitors (28 days)' : 'Measured on: Google\'s test (lab)',
                'title' => 'Page title now: ' . $v,
                'h1' => 'H1 now: ' . $v,
                'host' => 'Other address: ' . $v,
                'tested' => 'Address tested: ' . $v,
                'sitemap' => 'Sitemap: ' . $v,
                'coverage' => 'Google says: ' . $v,
                'lastCrawl' => 'Google last read it on: ' . $v,
                'upSince' => 'On the website since: ' . $v,
                'inspection' => 'Open it in Search Console: ' . $v,
                default => $k . ': ' . (is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            };
            $out[] = $line;
        }

        return implode("\n", $out);
    }

    // ------------------------------------------------------------------ keywords

    public static function keywords(Builder $q, SeoSite $site, string $filename): StreamedResponse
    {
        $header = [
            'Keyword', 'Site', 'Site address', 'Position on Google', 'Position before', 'Change (places, + is up)', 'Clicks (28 days)',
            'Times seen (28 days)', 'Click rate (%)', 'Searches a month', 'Difficulty (0-100)', 'Cost per click', 'Your page for it',
            'Page Google shows', 'Right page?', 'Where it stands', 'What to do', 'Open problems about it', 'Position, last 30 days',
            'Page title (last check)', 'H1 (last check)', 'Words on the page', 'Source', 'Position read on', 'Tracked since', 'Brief for an AI',
        ];

        // the open problems about a search phrase, by phrase
        $problems = SeoIssue::active()->where('siteId', $site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])
            ->whereIn('code', self::SEARCH_CODES)->whereNotNull('subject')->get()
            ->groupBy(fn (SeoIssue $i) => mb_strtolower(trim((string) $i->subject)));

        return self::stream($filename, $header, function (callable $put) use ($q, $site, $problems) {
            $n = 0;
            $since = Carbon::now('Asia/Manila')->subDays(30)->toDateString();
            $q->chunk(500, function (Collection $rows) use ($put, $site, $problems, $since, &$n) {
                $history = SeoKeywordPosition::whereIn('keywordId', $rows->pluck('id'))->where('day', '>=', $since)
                    ->orderBy('day')->get()->groupBy('keywordId');
                $pages = self::pagesFor($rows->map(fn (SeoKeyword $k) => [$site->id, $k->rankingUrl ?: $k->targetUrl]));
                foreach ($rows as $k) {
                    if ($n++ >= self::MAX_ROWS) {
                        return false;
                    }
                    $url = $k->rankingUrl ?: $k->targetUrl;
                    $put(self::keywordRow(
                        $k, $site,
                        $url ? ($pages[$site->id . '|' . sha1($url)] ?? null) : null,
                        $history[$k->id] ?? collect(),
                        $problems[mb_strtolower(trim((string) $k->keyword))] ?? collect()
                    ));
                }
            });
        });
    }

    public static function keywordRow(SeoKeyword $k, SeoSite $site, ?SeoPage $page, Collection $history, Collection $problems): array
    {
        $pos = $k->position !== null ? round($k->position, 1) : null;
        $prev = $k->previousPosition !== null ? round($k->previousPosition, 1) : null;
        $change = $pos !== null && $prev !== null ? round($prev - $pos, 1) : null;
        $ctr = $k->impressions ? round(((int) $k->clicks / (int) $k->impressions) * 100, 1) : null;
        $wrong = $k->targetUrl && $k->rankingUrl && self::pathOf($k->targetUrl) !== self::pathOf($k->rankingUrl);
        $right = $k->targetUrl && $k->rankingUrl ? ($wrong ? 'No: Google shows another page' : 'Yes') : '';

        $stands = match (true) {
            $pos === null => 'Not on Google yet',
            $pos <= 3 => 'Top 3',
            $pos <= 10 => 'First page (4-10), close to the top',
            $pos <= 20 => 'Second page (11-20), close to the top',
            default => 'Further down (past 20)',
        };

        $todo = [];
        if ($pos === null) {
            $todo[] = Analyzer::HOW['keyword_not_ranking'];
            if (!$k->targetUrl) {
                $todo[] = 'Choose the page for it (Set its page in SEO Manager > Keywords), so each check can tell whether Google shows that page.';
            }
        } else {
            $todo[] = match (true) {
                $pos <= 3 => 'Keep it there: refresh the page now and then and watch its click rate.',
                $pos <= 10 => 'It is on the first page but not in the top 3: answer this search near the top of the page, use the phrase in the title and a heading, and link to the page from related pages.',
                $pos <= 20 => Analyzer::HOW['striking_distance'],
                default => 'It is far from the first page: make the page the best answer for this search (more depth, steps, FAQs, pictures), use the phrase in the title, H1 and first paragraph, and get related pages and other sites to link to it.',
            };
            if ($wrong) {
                $todo[] = Analyzer::HOW['keyword_wrong_page'];
            }
            if ($prev !== null && $pos - $prev >= 5) {
                $todo[] = Analyzer::HOW['keyword_dropped'];
            }
            $expected = Analyzer::CTR_CURVE[max(1, (int) round($pos))] ?? 0.015;
            if ((int) $k->impressions >= 100 && $pos <= 15 && $ctr !== null && $ctr / 100 < $expected * 0.5) {
                $todo[] = Analyzer::HOW['low_ctr'];
            }
        }
        $todo = array_values(array_unique($todo));

        $open = $problems->map(fn (SeoIssue $i) => rtrim((string) $i->title, '. ') . ' (' . (self::SEVERITY[$i->severity] ?? $i->severity) . ', problem #' . $i->id . ')'
            . (trim((string) $i->instructions) !== '' ? ': ' . trim((string) $i->instructions) : ''))->values()->all();
        $trend = $history->filter(fn ($p) => $p->position !== null)
            ->map(fn ($p) => substr((string) $p->day, 0, 10) . ': ' . round($p->position, 1))->values()->all();

        $brief = ['Help the website ' . $site->name . ' (' . $site->url . ') rank higher on Google for the search "' . $k->keyword . '".'];
        if ($pos === null) {
            $brief[] = 'Google does not show the site for it yet (the last 28 days of Search Console).';
        } else {
            $brief[] = 'Average position on Google: ' . $pos . ($prev !== null ? ' (was ' . $prev . ')' : '') . '; last 28 days: '
                . number_format((int) $k->clicks) . ' clicks, seen ' . number_format((int) $k->impressions) . ' times' . ($ctr !== null ? ' (' . $ctr . '% click rate)' : '') . '.';
        }
        $facts = array_filter([
            $k->volume !== null ? number_format($k->volume) . ' searches a month' : null,
            $k->difficulty !== null ? 'difficulty ' . $k->difficulty . '/100' : null,
        ]);
        if ($facts) {
            $brief[] = ucfirst(implode(', ', $facts)) . '.';
        }
        if ($k->targetUrl) {
            $brief[] = 'Our page for it: ' . $k->targetUrl . ($wrong ? ' (but Google shows ' . $k->rankingUrl . ')' : '');
        } elseif ($k->rankingUrl) {
            $brief[] = 'Google shows: ' . $k->rankingUrl;
        }
        if ($page) {
            $brief[] = 'That page as the last check read it: ' . self::pageFacts($page) . '.';
        }
        if ($trend) {
            $brief[] = 'Position, last 30 days: ' . implode('; ', array_slice($trend, -10)) . '.';
        }
        $brief[] = 'What to do: ' . implode(' ', $todo);
        if ($open) {
            $brief[] = 'Open problems about it: ' . implode(' | ', $open);
        }

        return [
            $k->keyword,
            $site->name,
            $site->url,
            $pos,
            $prev,
            $change,
            $k->clicks,
            $k->impressions,
            $ctr,
            $k->volume,
            $k->difficulty,
            $k->cpc !== null ? round($k->cpc, 2) : null,
            $k->targetUrl,
            $k->rankingUrl,
            $right,
            $stands,
            implode("\n", $todo),
            implode("\n", $open),
            implode("\n", $trend),
            $page->title ?? '',
            $page->h1 ?? '',
            $page->words ?? '',
            $k->source,
            $k->positionAt ? substr((string) $k->positionAt, 0, 10) : '',
            $k->created_at ? $k->created_at->format('Y-m-d') : '',
            implode("\n", $brief),
        ];
    }

    // ------------------------------------------------------------------ the action plan

    const PLAN_AREA = ['technical' => 'Technical', 'content' => 'Content', 'links' => 'Links', 'schema' => 'Structured data', 'social' => 'Social sharing',
        'search' => 'Google search', 'visitors' => 'Visitors', 'keywords' => 'Keywords', 'goals' => 'Goals'];
    const PLAN_STATUS = [SeoPlanItem::TODO => 'To do', SeoPlanItem::DONE => 'Done', SeoPlanItem::SKIPPED => 'Skipped'];
    const PLAN_CHECK = [
        SeoPlanItem::WAITING => 'Not seen yet, looked at again', SeoPlanItem::OK => 'Yes, seen on the website', SeoPlanItem::CHANGED => 'The page changed',
        SeoPlanItem::MISSING => 'No, not on the website', SeoPlanItem::BACK => 'It was, then the problem came back', SeoPlanItem::UNSEEN => 'Cannot be seen on the website',
    ];

    const PLAN_HEADER = [
        'Item ID', 'Company', 'Batch', 'Task group', 'No.', 'Site', 'Site address', 'What to do', 'How', 'Why', 'Page', 'Search phrase', 'Kind', 'Impact', 'Work',
        'Data it comes from', 'Problems it covers', 'Status', 'Done on', 'Done by', 'Address of the new page or link', 'Note', 'Really done?', 'What was seen',
        'Looked at on', 'Page title (last check)', 'Meta description (last check)', 'H1 (last check)', 'Words on the page', 'Your note for the AI', 'Brief for an AI',
    ];

    /** The things of a batch (or all that is still to do for a company), each with a brief for an AI. */
    public static function plan(Builder $q, Collection $batches, Collection $sites, string $filename): StreamedResponse
    {
        // company by company (an export of every company), then batch by batch
        $items = $q->get()->sortBy(fn (SeoPlanItem $i) => [(string) $batches[$i->batchId]->businessKey, $batches[$i->batchId]->number, $i->itemOrder, $i->id])->values()->take(self::MAX_ROWS);

        return self::stream($filename, self::PLAN_HEADER, self::planRows($items, $batches, $sites));
    }

    /**
     * A batch as a .zip with one CSV file per task group, in the order they are worked through
     * ("1-connect-your-data.csv", ...). Returns the path of the file, in storage/app/tmp.
     */
    public static function planZip(SeoPlanBatch $batch, Collection $sites): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('This server cannot make .zip files (PHP zip extension missing).');
        }
        $dir = storage_path('app/tmp');
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not prepare a folder for the download.');
        }
        $path = $dir . '/seo-plan-' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not make the .zip file.');
        }
        $groups = $batch->items()->get()->groupBy(fn (SeoPlanItem $i) => $i->group());
        $n = 0;
        foreach (TaskGroups::ALL as $key => [$name]) {
            if (isset($groups[$key])) {
                $out = fopen('php://temp', 'w+');
                self::write($out, self::PLAN_HEADER, self::planRows($groups[$key], collect([$batch->id => $batch]), $sites));
                rewind($out);
                $zip->addFromString(++$n . '-' . Str::slug($name) . '.csv', (string) stream_get_contents($out));
                fclose($out);
            }
        }
        if (!$zip->close() || !$n) {
            @unlink($path);
            throw new RuntimeException($n ? 'Could not make the .zip file.' : 'There is nothing in this batch.');
        }

        return $path;
    }

    /** Writes the rows of these things: for stream() and write(). */
    private static function planRows(Collection $items, Collection $batches, Collection $sites): callable
    {
        return function (callable $put) use ($items, $batches, $sites) {
            $day = fn ($d) => $d ? $d->copy()->timezone('Asia/Manila')->format('Y-m-d H:i') : '';
            foreach ($items->chunk(200) as $rows) {
                $pages = self::planPages($rows);
                $issues = SeoIssue::whereIn('id', $rows->pluck('issueIds')->flatten()->filter()->unique()->values())->get()->keyBy('id');
                foreach ($rows as $i) {
                    $site = $sites[$i->siteId] ?? null;
                    $mine = $issues->only($i->issueIds ?: []);
                    $page = $i->url ? ($pages[$i->siteId . '|' . sha1($i->url)] ?? null) : null;
                    $put([
                        $i->id, $batches[$i->batchId]->business(), $batches[$i->batchId]->name(), TaskGroups::name($i->group()), $i->itemOrder, $site->name ?? '', $site->url ?? '',
                        $i->title, $i->what, $i->why, $i->url, $i->keyword, self::PLAN_AREA[$i->area] ?? $i->area, ucfirst((string) $i->impact), ucfirst((string) $i->effort),
                        implode(', ', array_filter(array_map(fn ($s) => PlanDrafts::SOURCE_LABEL[$s] ?? null, $i->sources ?: []))),
                        $mine->map(fn (SeoIssue $x) => '#' . $x->id . ' ' . rtrim((string) $x->title, '. ') . ($x->url ? ' (' . $x->url . ')' : ''))->implode("\n"),
                        self::PLAN_STATUS[$i->status] ?? $i->status, $day($i->doneAt), $i->doneBy, $i->resultUrl, $i->note,
                        self::PLAN_CHECK[$i->checkState] ?? '', $i->checkNote, $day($i->checkedAt),
                        $page->title ?? '', $page->metaDescription ?? '', $page->h1 ?? '', $page->words ?? '', $i->aiNote,
                        self::planBrief($i, $site, $mine, $page),
                    ]);
                }
            }
        };
    }

    /** One thing to do, said to an AI (or to a person who has never seen this app). */
    public static function planBrief(SeoPlanItem $i, ?SeoSite $site, Collection $issues, ?SeoPage $page): string
    {
        $b = $site ? ($site->business()['name'] ?? '') : '';
        $out = ['Do this SEO job on the website ' . ($site ? $site->name . ' (' . $site->url . ')' : '') . ($b !== '' ? ', of the business ' . $b : '') . ': ' . rtrim((string) $i->title, '. ') . '.'];
        if ($i->url) {
            $out[] = 'Page: ' . $i->url;
        }
        if ($i->keyword) {
            $out[] = 'Search phrase: "' . $i->keyword . '"';
        }
        $out[] = 'What to change: ' . $i->what;
        if (trim((string) $i->why) !== '') {
            $out[] = 'Why: ' . $i->why;
        }
        foreach ($issues->take(12) as $x) {
            $ev = self::evidence((array) ($x->evidence ?: []));
            $out[] = '- Problem: ' . rtrim((string) $x->title, '. ') . ($x->url && $x->url !== $i->url ? ' (' . $x->url . ')' : '') . '.'
                . ($ev !== '' ? ' ' . mb_substr(str_replace("\n", '; ', $ev), 0, 600) . '.' : '')
                . ($x->fixField && trim((string) $x->currentValue) !== '' ? ' Now: "' . $x->currentValue . '".' : '')
                . ($x->fixField && trim((string) $x->proposedValue) !== '' ? ' Suggested ' . mb_strtolower(self::FIELD[$x->fixField] ?? 'text') . ': "' . $x->proposedValue . '".' : '');
        }
        if ($issues->count() > 12) {
            $out[] = '- and ' . ($issues->count() - 12) . ' more like these.';
        }
        if ($page) {
            $out[] = 'The page as the last check read it: ' . self::pageFacts($page) . '.';
        }
        if ($i->status === SeoPlanItem::DONE && in_array($i->checkState, [SeoPlanItem::MISSING, SeoPlanItem::BACK], true)) {
            $out[] = 'It was marked done, but the website does not show it: ' . $i->checkNote;
        }
        if (trim((string) $i->aiNote) !== '') {
            $out[] = self::OWNER . $i->aiNote;
        }

        return implode("\n", $out);
    }

    /** The pages of plan items as the last check read them. */
    public static function planPages(Collection $items): Collection
    {
        return self::pagesFor($items->map(fn (SeoPlanItem $i) => [$i->siteId, $i->url]));
    }

    // ------------------------------------------------------------------ shared

    /**
     * What the last check read on these pages, keyed "siteId|sha1(url)".
     *
     * @param Collection $pairs [siteId, url] pairs
     */
    private static function pagesFor(Collection $pairs): Collection
    {
        $pairs = $pairs->filter(fn ($p) => !empty($p[1]));
        if ($pairs->isEmpty()) {
            return collect();
        }

        return SeoPage::whereIn('siteId', $pairs->pluck(0)->unique()->values())
            ->whereIn('urlHash', $pairs->map(fn ($p) => sha1($p[1]))->unique()->values())
            ->get()->keyBy(fn (SeoPage $p) => $p->siteId . '|' . $p->urlHash);
    }

    private static function pageFacts(SeoPage $p): string
    {
        return implode(', ', array_filter([
            trim((string) $p->title) !== '' ? 'title "' . $p->title . '"' : 'no title',
            trim((string) $p->metaDescription) !== '' ? 'description "' . $p->metaDescription . '"' : 'no meta description',
            trim((string) $p->h1) !== '' ? 'H1 "' . $p->h1 . '"' : 'no H1',
            $p->words !== null ? $p->words . ' words' : null,
            $p->loadMs !== null ? 'answers in ' . round($p->loadMs / 1000, 1) . ' s' : null,
            $p->httpStatus ? 'HTTP ' . $p->httpStatus : null,
        ]));
    }

    private static function pathOf(?string $url): string
    {
        return rtrim((string) parse_url((string) $url, PHP_URL_PATH), '/');
    }

    /** A download that writes the rows as they are read. $fill gets a put(array $row) function. */
    private static function stream(string $filename, array $header, callable $fill): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $fill) {
            $out = fopen('php://output', 'w');
            self::write($out, $header, $fill);
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    /** A whole CSV file into $out: the mark that tells Excel it is UTF-8, the header, the rows. */
    private static function write($out, array $header, callable $fill): void
    {
        fwrite($out, "\xEF\xBB\xBF");
        self::put($out, $header);
        $fill(fn (array $row) => self::put($out, $row));
    }

    private static function put($out, array $row): void
    {
        fputcsv($out, array_map([self::class, 'cell'], $row), ',', '"', '', "\r\n");
    }

    /** One cell: numbers as they are, text with its line breaks made "\n", formula starts defused. */
    public static function cell($v)
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'Yes' : 'No';
        }
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        $v = str_replace(["\r\n", "\r"], "\n", (string) $v);
        if ($v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t"], true)) {
            $v = "'" . $v;
        }

        return $v;
    }
}
