<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoFixLog;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Fixers\Fixer;
use App\Modules\SeoManager\Services\Plans\PlanNotes;
use Carbon\Carbon;
use RuntimeException;

/**
 * Approve, Undo, Mark done, Dismiss, and "Write it with AI" for one issue.
 *
 * Approve changes the page itself ONLY when the issue's fixType is auto and its fixer still
 * finds the row behind the page (TouristGuide.ph: rg_* through RgDb; anee.io: as_site_pages).
 * The change is read back after writing: the page counts as changed only if the database now
 * holds the new value. Every change is logged with before / after, and Undo puts the old
 * value back unless someone changed it again since. Everywhere else Approve makes the issue a
 * "do it by hand" task with the exact change to copy, and nothing is claimed as fixed.
 */
final class Fixes
{
    /**
     * @return array{applied: bool, message: string, logId?: int}
     */
    public static function approve(SeoIssue $issue, ?string $value, int $userId, ?string $by = null): array
    {
        if (!in_array($issue->status, [SeoIssue::OPEN, SeoIssue::MANUAL], true)) {
            throw new RuntimeException('This problem is not open any more.');
        }
        $value = $value !== null ? trim(preg_replace('/\s+/u', ' ', $value)) : null;
        $edited = $value !== null && $value !== '' && $value !== trim((string) $issue->proposedValue);
        $value = ($value === null || $value === '') ? trim((string) $issue->proposedValue) : $value;

        $site = SeoSite::find($issue->siteId);
        $fixer = $issue->fixType === 'auto' && $issue->fixField ? Fixer::byKey($issue->fixer) : null;
        $target = $fixer && $issue->url ? $fixer->locate($issue->url, $issue->fixField) : null;

        if (!$target) {
            // a task to do by hand
            $set = ['status' => SeoIssue::MANUAL];
            if ($value !== '' && $issue->fixField) {
                $set['proposedValue'] = $value;
                $set['proposedBy'] = $edited ? 'you' : $issue->proposedBy;
            }
            if ($issue->fixType === 'auto') {
                $set['fixType'] = 'manual';   // the row is gone: say so, never pretend
            }
            $issue->update($set);

            $why = $issue->fixType === 'auto' || isset($set['fixType'])
                ? 'DS AXIS could not find this page\'s row any more, so it is a task to do by hand.'
                : 'DS AXIS cannot change this site\'s pages itself, so it is on the to-do list with the change to make.';

            return ['applied' => false, 'message' => $why];
        }

        if ($value === '') {
            throw new RuntimeException('Write the new ' . ($issue->fixField === 'title' ? 'title' : 'description') . ' first (or let the AI write one).');
        }
        $max = $fixer->maxLength($issue->fixField);
        if (mb_strlen($value) > $max) {
            throw new RuntimeException('That is ' . mb_strlen($value) . ' characters; this page takes at most ' . $max . '.');
        }

        $before = $fixer->read($target);
        $who = $by ?: Analyzer::who($userId);
        $fixer->write($target, $value, $who);
        $after = $fixer->read($target);
        if (trim((string) $after) !== $value) {
            // put it back as it was and say it did not work
            try {
                $fixer->write($target, $before, $who);
            } catch (\Throwable $e) {
            }
            throw new RuntimeException('The change did not stick (the page still reads "' . mb_substr((string) $after, 0, 80) . '"). Nothing was changed.');
        }

        $now = Carbon::now();
        $log = SeoFixLog::create([
            'usersId' => $issue->usersId, 'siteId' => $issue->siteId, 'issueId' => $issue->id, 'fixer' => $target['fixer'],
            'target' => $target + ['field' => $issue->fixField], 'before' => $before, 'after' => $after, 'appliedBy' => $who, 'appliedAt' => $now,
        ]);

        // this problem and the others about the same field of the same page are now fixed
        $same = SeoIssue::active()->where('siteId', $issue->siteId)->where('url', $issue->url)->where('fixField', $issue->fixField)
            ->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->get();
        foreach ($same as $i) {
            $i->update([
                'status' => SeoIssue::APPLIED, 'appliedAt' => $now, 'currentValue' => $after,
                'proposedValue' => $i->id === $issue->id ? $value : $i->proposedValue,
                'proposedBy' => $i->id === $issue->id && $edited ? 'you' : $i->proposedBy,
            ]);
        }

        // the stored page facts follow, so the site page shows the new value before the next check
        if ($site) {
            SeoPage::where('siteId', $site->id)->where('urlHash', sha1($issue->url))
                ->update([$issue->fixField === 'title' ? 'title' : 'metaDescription' => $after]);
        }

        return ['applied' => true, 'message' => 'Changed on the page: ' . ($target['label'] ?? $target['table']) . '. You can undo it.', 'logId' => $log->id];
    }

    /** Put the old value back. Refuses when the page was changed again since (that change would be lost). */
    public static function undo(SeoFixLog $log, int $userId): array
    {
        if ($log->undoneAt) {
            throw new RuntimeException('This change was already undone.');
        }
        $target = (array) $log->target;
        $fixer = Fixer::byKey($log->fixer);
        if (!$fixer || empty($target['table'])) {
            throw new RuntimeException('DS AXIS cannot change this page any more.');
        }
        $now = $fixer->read($target);
        if (trim((string) $now) !== trim((string) $log->after)) {
            throw new RuntimeException('The page was changed again since (it now reads "' . mb_substr((string) $now, 0, 80) . '"); undoing would lose that change.');
        }
        $who = Analyzer::who($userId);
        $fixer->write($target, $log->before, $who);
        $log->update(['undoneAt' => Carbon::now()]);

        $field = $target['field'] ?? null;
        $q = SeoIssue::active()->where('siteId', $log->siteId)->where('status', SeoIssue::APPLIED);
        $q->where(function ($w) use ($log, $target, $field) {
            $w->where('id', $log->issueId);
            if ($field && !empty($target['url'])) {
                $w->orWhere(fn ($x) => $x->where('url', $target['url'])->where('fixField', $field));
            }
        });
        $again = $q->get();
        foreach ($again as $i) {
            $i->update(['status' => SeoIssue::OPEN, 'appliedAt' => null, 'currentValue' => $log->before]);
        }
        if ($field && !empty($target['url'])) {
            SeoPage::where('siteId', $log->siteId)->where('urlHash', sha1($target['url']))
                ->update([$field === 'title' ? 'title' : 'metaDescription' => $log->before]);
        }

        return ['message' => 'Put back: "' . mb_substr((string) $log->before, 0, 80) . '"', 'issues' => $again];
    }

    /** "Write it with AI": a new title / description and how-to for one issue. */
    public static function suggest(SeoIssue $issue, SeoSetting $settings): SeoIssue
    {
        $ai = new SeoAi($settings);
        if (!$ai->ready()) {
            throw new RuntimeException('No Claude key yet: add one in SEO Manager > Settings.');
        }
        $site = SeoSite::findOrFail($issue->siteId);
        $page = $issue->url ? SeoPage::where('siteId', $site->id)->where('urlHash', sha1($issue->url))->first() : null;
        $b = $site->business();

        $input = array_filter([
            'site' => $site->name . ' (' . $site->url . ')',
            'business' => $b['name'] ?? $site->businessKey,
            'problem' => $issue->title,
            'detail' => $issue->detail,
            'evidence' => $issue->evidence ?: null,
            'page' => $issue->url,
            'search' => $issue->subject,
            'field' => $issue->fixField,
            'currentValue' => $issue->currentValue,
            'pageTitle' => $page->title ?? null,
            'pageH1' => $page->h1 ?? null,
            'pageDescription' => $page->metaDescription ?? null,
            'pageWords' => $page->words ?? null,
            'ruleOfThumb' => Analyzer::HOW[$issue->code] ?? null,
            'ownerNote' => $note = PlanNotes::forIssues(collect([$issue]))[$issue->id] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $max = $issue->fixField ? ($issue->fixField === 'title' ? 60 : 155) : null;
        $system = 'You are the SEO writer for a business in the Philippines. Plain, simple English, no jargon. Never invent facts about the business. '
            . ($issue->fixField
                ? 'Write proposedValue: the new page ' . ($issue->fixField === 'title' ? 'title (50-60 characters, the main search phrase first)' : 'meta description (140-155 characters, answers the search and invites the click)')
                    . ' in the language of the page, at most ' . $max . ' characters. '
                : 'proposedValue stays empty. ')
            . 'Write instructions: the exact change to make by hand, short, with the words to use.'
            . ($note !== null ? ' ' . PlanNotes::RULE : '');
        $schema = [
            'type' => 'object',
            'properties' => ['proposedValue' => ['type' => 'string'], 'instructions' => ['type' => 'string']],
            'required' => ['proposedValue', 'instructions'],
            'additionalProperties' => false,
        ];
        $out = $ai->json($system, json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $schema, 4000, 'low');

        $set = [];
        $val = trim((string) ($out['proposedValue'] ?? ''));
        if ($val !== '' && $issue->fixField) {
            $set['proposedValue'] = mb_substr($val, 0, $issue->fixField === 'title' ? 120 : 320);
            $set['proposedBy'] = 'ai';
        }
        $how = trim((string) ($out['instructions'] ?? ''));
        if ($how !== '') {
            $set['instructions'] = mb_substr($how, 0, 2000);
        }
        if (!$set) {
            throw new RuntimeException('The AI had nothing better to suggest.');
        }
        $issue->update($set);

        return $issue->refresh();
    }
}
